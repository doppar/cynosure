<?php

namespace Doppar\Cynosure\Tests\Unit;

use Doppar\Cynosure\Recording\Recorder;
use Doppar\Cynosure\Storage\Store;
use Doppar\Cynosure\Tests\Support\FlakyJob;
use Doppar\Cynosure\Tests\TestCase;
use Doppar\Queue\QueueWorker;
use Doppar\Queue\Signals\JobFailed;
use Doppar\Queue\Signals\JobProcessed;
use Doppar\Queue\Signals\JobReleased;
use Doppar\Queue\Signals\JobStarted;

class RecorderTest extends TestCase
{
    /**
     * @var array<int, string>
     */
    private array $reports = [];

    private function recorder(int $perMinute = 60, ?Store $store = null): Recorder
    {
        return new Recorder($store ?? $this->store(), $perMinute, $this->clock(), function (string $message): void {
            $this->reports[] = $message;
        });
    }

    private function processed(string $class = FlakyJob::class): JobProcessed
    {
        return new JobProcessed('database', 'default', 'job_1', $class, new FlakyJob(), 1, 12.6);
    }

    public function testARealWorkerIsRecorded(): void
    {
        $recorder = $this->recorder();
        $this->bus->on(JobStarted::class, $recorder->started(...));
        $this->bus->on(JobProcessed::class, $recorder->processed(...));
        $this->bus->on(JobReleased::class, $recorder->released(...));
        $this->bus->on(JobFailed::class, $recorder->failed(...));

        $queue = $this->queue();
        $worker = new QueueWorker($queue);
        $queue->push(new FlakyJob());
        $this->now += 7;
        $this->runQuietly($worker);

        FlakyJob::$fails = false;
        $queue->push(new FlakyJob());
        $this->runQuietly($worker);
        $recorder->flush();

        [$processed, $failed] = $this->store()->history();
        $this->assertSame(['processed', 'failed'], [$processed['status'], $failed['status']]);
        $this->assertSame(FlakyJob::class, $failed['job_class']);
        $this->assertSame(7, (int) $failed['waited']);
        $this->assertSame(0, (int) $processed['waited']);
        $this->assertSame('DomainException', $failed['exception_class']);
        $this->assertSame('The <b>card</b> was declined', $failed['message']);
        $this->assertNotNull($queue->connection()->findFailed($failed['failed_id']));
        $this->assertStringNotContainsString('private data', (string) json_encode($failed));

        $totals = $this->store()->totals(Store::MINUTE, 0)[0];
        $this->assertSame([1, 1, 7, 2], [$totals['processed'], $totals['failed'], $totals['wait_total'], $totals['wait_count']]);
    }

    public function testRecordsAreWrittenEveryFewSecondsOnly(): void
    {
        $recorder = $this->recorder();
        $recorder->processed($this->processed());
        $recorder->processed($this->processed());

        $this->assertSame(1, $this->store()->totals(Store::MINUTE, 0)[0]['processed']);

        $this->now += Recorder::FLUSH_EVERY;
        $recorder->flushWhenDue();

        $this->assertSame(2, $this->store()->totals(Store::MINUTE, 0)[0]['processed']);
    }

    public function testFinishedJobsAreSampledButAlwaysCounted(): void
    {
        $recorder = $this->recorder(3);

        for ($i = 0; $i < 10; $i++) {
            $recorder->processed($this->processed());
        }

        $recorder->failed(new JobFailed('database', 'default', 'job_2', FlakyJob::class, null, 1, null, 5, new \Exception("bad \xB1"), \Exception::class));
        $this->now += 60;
        $recorder->processed($this->processed());
        $recorder->flush();

        $this->assertCount(5, $this->store()->history());
        $this->assertCount(1, $this->store()->history(['status' => 'failed']));
        $this->assertSame(11, $this->store()->totals(Store::MINUTE, 0)[0]['processed']);
    }

    public function testNothingIsLostWhileTheDatabaseIsUnavailable(): void
    {
        $recorder = $this->recorder(5000);
        $this->pdo->exec('ALTER TABLE cynosure_metrics RENAME TO away');

        for ($i = 0; $i < 1500; $i++) {
            $recorder->processed($this->processed());
        }

        $this->assertFalse($recorder->flush());
        $this->assertCount(1, $this->reports);

        $this->pdo->exec('ALTER TABLE away RENAME TO cynosure_metrics');
        $this->now += Recorder::RETRY_AFTER;
        $recorder->flushWhenDue();

        $this->assertSame(1500, $this->store()->totals(Store::MINUTE, 0)[0]['processed']);
        $this->assertCount(Recorder::BUFFER_LIMIT, $this->store()->history([], null, 5000));
    }

    public function testAForkedJobDoesNotWriteTheRecordsOfItsWorker(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('The pcntl extension is required.');
        }

        $recorder = $this->recorder();
        $recorder->processed($this->processed());
        $child = pcntl_fork();

        if ($child === 0) {
            $written = $recorder->flush();
            posix_kill(posix_getpid(), $written ? SIGKILL : SIGTERM);
        }

        pcntl_waitpid($child, $status);
        $this->assertSame(SIGTERM, pcntl_wtermsig($status));
    }

    public function testLongAndAnonymousClassNamesAreShortened(): void
    {
        $recorder = $this->recorder();
        $recorder->processed($this->processed("class@anonymous\0/secret/path.php:3"));
        $recorder->processed($this->processed(str_repeat('A', 300)));
        $recorder->flush();

        $classes = array_column($this->store()->totals(Store::MINUTE, 0, ['job_class']), 'job_class');
        sort($classes);
        $this->assertSame([str_repeat('A', 191), 'class@anonymous'], $classes);
    }
}
