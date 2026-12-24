<?php

namespace Doppar\Cynosure\Tests\Storage;

use Doppar\Cynosure\Recording\JobEntry;
use Doppar\Cynosure\Recording\Tally;
use Doppar\Cynosure\Storage\MissingTables;
use Doppar\Cynosure\Storage\Store;
use Doppar\Cynosure\Tests\TestCase;

class StoreTest extends TestCase
{
    private function tally(int $minute, int $processed = 1, string $class = 'App\Jobs\Mail', string $queue = 'default'): Tally
    {
        $tally = new Tally('database', $queue, $class, $minute);
        $tally->processed = $processed;
        $tally->failed = 1;
        $tally->addRuntime(100 * $processed);
        $tally->addWait(4);

        return $tally;
    }

    private function entry(string $status = JobEntry::PROCESSED, int $finishedAt = 100, string $queue = 'default'): JobEntry
    {
        return new JobEntry('database', $queue, 'App\Jobs\Mail', 'job_1', $status, 1, 25, 3, null, null, null, 'web:1', $finishedAt);
    }

    public function testCountersOfTheSameMinuteAreAdded(): void
    {
        $this->store()->record([$this->tally(7200, 2)], []);
        $this->store()->record([$this->tally(7200, 5)], []);

        $rows = $this->store()->totals(Store::MINUTE, 0, ['bucket']);

        $this->assertCount(1, $rows);
        $this->assertSame(7200, $rows[0]['bucket']);
        $this->assertSame(7, $rows[0]['processed']);
        $this->assertSame(2, $rows[0]['failed']);
        $this->assertSame(700, $rows[0]['runtime_total']);
        $this->assertSame(500, $rows[0]['runtime_max']);
        $this->assertSame(8, $rows[0]['wait_total']);
        $this->assertSame(4, $rows[0]['wait_max']);
    }

    public function testMinutesAreAlsoAddedToTheirHour(): void
    {
        $this->store()->record([$this->tally(7200, 2), $this->tally(7260, 3), $this->tally(10800, 1)], []);

        $rows = $this->store()->totals(Store::HOUR, 0, ['bucket']);

        $this->assertSame([7200 => 5, 10800 => 1], array_column($rows, 'processed', 'bucket'));
        $this->assertCount(3, $this->store()->totals(Store::MINUTE, 0, ['bucket']));
    }

    public function testManySeriesAreSavedInOneCall(): void
    {
        $tallies = array_map(fn(int $i): Tally => $this->tally(7200, 1, "App\\Jobs\\Job{$i}"), range(1, 130));
        $this->store()->record($tallies, array_fill(0, 130, $this->entry()));

        $this->assertSame(130, $this->store()->totals(Store::MINUTE, 0)[0]['processed']);
        $this->assertCount(130, $this->store()->history([], null, 500));
    }

    public function testTotalsCanBeLimitedToOneQueue(): void
    {
        $this->store()->record([$this->tally(7200, 2), $this->tally(7200, 9, 'App\Jobs\Mail', 'emails')], []);

        $this->assertSame(9, $this->store()->totals(Store::MINUTE, 0, [], 'database', 'emails')[0]['processed']);
        $this->assertSame(0, $this->store()->totals(Store::MINUTE, 0, [], 'redis')[0]['processed']);
        $this->assertSame(0, $this->store()->totals(Store::MINUTE, 7201)[0]['processed']);
        $this->assertSame(0, $this->store()->totals(Store::MINUTE, 0, [], null, null, null, 7200)[0]['processed']);
        $this->assertSame(0, $this->store()->totals(Store::MINUTE, 0, [], null, null, 'App\Jobs\Other')[0]['processed']);
    }

    public function testNothingIsSavedWhenOnePartFails(): void
    {
        $this->pdo->exec('DROP TABLE cynosure_jobs');

        try {
            $this->store()->record([$this->tally(7200)], [$this->entry()]);
            $this->fail('An exception was expected');
        } catch (MissingTables $e) {
            $this->assertStringContainsString('php pool migrate', $e->getMessage());
        }

        $this->assertSame([], $this->store()->totals(Store::MINUTE, 0, ['bucket']));
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testHistoryIsPagedAndFiltered(): void
    {
        $this->store()->record([], [$this->entry(), $this->entry(JobEntry::FAILED), $this->entry(JobEntry::PROCESSED, 100, 'emails')]);

        $first = $this->store()->history([], null, 2);
        $second = $this->store()->history([], (int) $first[1]['id'], 2);

        $this->assertSame(['emails', 'default'], array_column($first, 'queue'));
        $this->assertCount(1, $second);
        $this->assertCount(1, $this->store()->history(['status' => JobEntry::FAILED]));
        $this->assertCount(1, $this->store()->history(['queue' => 'emails', 'status' => JobEntry::PROCESSED]));
        $this->assertCount(0, $this->store()->history(['job_class' => "x' OR 1=1 --"]));
    }

    public function testHistoryCanBeSearched(): void
    {
        $this->store()->record([
            new Tally('database', 'default', $this->entry()->jobClass, 7200),
            new Tally('database', 'default', 'App\Jobs\Send_Bill', 7200),
        ], [$this->entry(), new JobEntry('database', 'default', 'App\Jobs\Send_Bill', 'job_2', 'processed', 1, 1, 1, null, null, null, 'web:1', 100)]);

        $this->assertCount(1, $this->store()->history(['search' => 'send_b']));
        $this->assertCount(1, $this->store()->history(['search' => 'job_2']));
        $this->assertCount(2, $this->store()->history(['search' => 'app\jobs']));
        $this->assertCount(0, $this->store()->history(['search' => 'job%']));
    }

    public function testFailuresAreGroupedByReason(): void
    {
        $failure = static fn(string $class, string $message, int $at): JobEntry => new JobEntry(
            'database', 'default', 'App\Jobs\Mail', null, JobEntry::FAILED, 1, 1, 1, null, $class, $message, 'web:1', $at
        );
        $this->store()->record([], [
            $failure('TimeoutError', 'slow', 100), $failure('CardError', 'first', 101), $failure('CardError', 'last', 102),
            $failure('CardError', 'too old', 10), $this->entry(),
        ]);

        $reasons = $this->store()->failureReasons(50);

        $this->assertSame(['CardError', 'TimeoutError'], array_column($reasons, 'exception_class'));
        $this->assertSame([2, 1], array_map('intval', array_column($reasons, 'failures')));
        $this->assertSame('App\Jobs\Mail', $reasons[0]['job_class']);
        $this->assertSame([], $this->store()->failureReasons(50, 'redis'));
    }

    public function testTheBacklogOfAllQueuesIsAdded(): void
    {
        $store = $this->store();
        $queue = static fn(string $name, int $waiting): array => ['connection' => 'database', 'queue' => $name, 'waiting' => $waiting];
        $store->recordBacklog([$queue('a', 5), $queue('b', 7)], 6005);
        $store->recordBacklog([$queue('a', 1), $queue('b', 2)], 6065);

        $this->assertSame([6000 => 12, 6060 => 3], $store->backlog(6000, 60));
        $this->assertSame([6000 => 12], $store->backlog(0, 300));
        $this->assertSame([6000 => 5], $store->backlog(0, 300, 'database', 'a'));
        $this->assertSame(2, $store->pruneBacklog(6060));
    }

    public function testAnAlertIsOpenedOnceUntilItIsResolved(): void
    {
        $store = $this->store();

        $this->assertTrue($store->openAlert('key', 'wait_time', 'database', 'emails', 'Slow', 100));
        $this->assertFalse($store->openAlert('key', 'wait_time', 'database', 'emails', 'Slow', 101));
        $this->assertCount(1, $store->openAlerts());

        $this->assertTrue($store->resolveAlert('key', 200));
        $this->assertFalse($store->resolveAlert('key', 201));
        $this->assertSame([], $store->openAlerts());
        $this->assertCount(1, $store->resolvedAlerts());

        $this->assertTrue($store->openAlert('key', 'wait_time', 'database', 'emails', 'Slow', 300));
    }

    public function testAReminderCanBeClaimedOnlyOnce(): void
    {
        $store = $this->store();
        $store->openAlert('key', 'wait_time', 'database', null, 'Slow', 100);

        $this->assertFalse($store->claimReminder('key', 'Slower', 100, 200));
        $this->assertTrue($store->claimReminder('key', 'Slower', 101, 200));
        $this->assertFalse($store->claimReminder('key', 'Slower', 101, 200));
        $this->assertSame('Slower', $store->openAlerts()[0]['message']);
    }

    public function testOldRecordsArePruned(): void
    {
        $store = $this->store();
        $store->record(
            [$this->tally(60), $this->tally(7200)],
            [...array_fill(0, 1200, $this->entry()), $this->entry(JobEntry::FAILED), $this->entry(JobEntry::PROCESSED, 900)]
        );

        $this->assertSame(1200, $store->pruneHistory([JobEntry::PROCESSED, JobEntry::RELEASED], 500));
        $this->assertCount(2, $store->history());
        $this->assertSame(1, $store->pruneMetrics(Store::MINUTE, 7200));
        $this->assertCount(2, $store->totals(Store::HOUR, 0, ['bucket']));

        $store->openAlert('open', 'wait_time', 'database', null, 'Slow', 1);
        $store->openAlert('closed', 'wait_time', 'database', null, 'Slow', 1);
        $store->resolveAlert('closed', 2);
        $this->assertSame(1, $store->pruneAlerts(10));
        $this->assertCount(1, $store->openAlerts());
    }
}
