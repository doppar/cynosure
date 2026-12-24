<?php

namespace Doppar\Cynosure\Tests\Http;

use Doppar\Authorizer\Authorizer;
use Doppar\Cynosure\Http\ActionController;
use Doppar\Cynosure\Http\DataController;
use Doppar\Cynosure\Recording\JobEntry;
use Doppar\Cynosure\Signals\QueueActionPerformed;
use Doppar\Cynosure\Support\Access;
use Doppar\Cynosure\Support\Monitor;
use Doppar\Cynosure\Support\Settings;
use Doppar\Cynosure\Support\ShortCache;
use Doppar\Cynosure\Tests\Support\FakeCache;
use Doppar\Cynosure\Tests\Support\FlakyJob;
use Doppar\Cynosure\Tests\TestCase;
use Doppar\Queue\QueueManager;
use Doppar\Queue\QueueWorker;
use Phaseolies\Http\Exceptions\HttpException;
use Phaseolies\Http\Response\JsonResponse;

class ControllerTest extends TestCase
{
    private QueueManager $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = time() - 10;
        $this->manager = $this->queue();
        $this->listen(QueueActionPerformed::class);
    }

    private function access(string ...$abilities): Access
    {
        $guard = new Authorizer();
        $guard->resolveUserUsing(static fn(): object => (object) ['id' => 7]);

        foreach ($abilities as $ability) {
            $guard->define($ability, static fn(): bool => true);
        }

        return new Access($guard, Settings::fromConfig());
    }

    private function monitor(): Monitor
    {
        return new Monitor($this->manager, $this->store(), Settings::fromConfig(), $this->clock());
    }

    private function actions(string ...$abilities): ActionController
    {
        $access = $this->access(...($abilities ?: ['viewQueueMonitor', 'manageQueueMonitor']));

        return new ActionController($access, $this->manager, $this->monitor(), new ShortCache(new FakeCache()), $this->bus);
    }

    private function data(): DataController
    {
        return new DataController($this->access('viewQueueMonitor'));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(JsonResponse $response, int $status = 200): array
    {
        $this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true);
    }

    private function failJobs(int $count, string $queue = 'default'): void
    {
        $worker = new QueueWorker($this->manager);

        for ($i = 0; $i < $count; $i++) {
            $this->manager->push((new FlakyJob())->onQueue($queue));
            $this->runQuietly($worker, $queue);
        }
    }

    public function testActionsNeedTheManageAbility(): void
    {
        $this->expectException(HttpException::class);
        $this->actions('viewQueueMonitor');
    }

    public function testDataNeedsTheViewAbility(): void
    {
        $this->expectException(HttpException::class);
        new DataController($this->access());
    }

    public function testAQueueCanBePausedAndResumed(): void
    {
        $this->json($this->actions()->pause($this->request(['queue' => 'emails'])));
        $this->assertSame(['emails'], $this->manager->pausedQueues());

        $this->json($this->actions()->resume($this->request(['queue' => 'emails'])));
        $this->assertSame([], $this->manager->pausedQueues());

        $this->json($this->actions()->pause($this->request()), 422);
        $this->json($this->actions()->pause($this->request(['queue' => 'a', 'connection' => 'other'])), 422);
        $this->assertSame(['pause', 'resume'], array_column($this->signals, 'action'));
        $this->assertSame(7, $this->signals[0]->userId);
    }

    public function testAFailedJobIsShownWithoutItsPayload(): void
    {
        $this->failJobs(1);

        $list = $this->json($this->data()->failed($this->request(), $this->manager, $this->monitor()));
        $job = $this->json($this->data()->failedJob($this->request(['id' => $list['jobs'][0]['id']]), $this->manager, $this->monitor()));

        $this->assertSame(1, $list['total']);
        $this->assertSame(FlakyJob::class, $job['jobClass']);
        $this->assertStringContainsString('The <b>card</b> was declined', $job['exception']);
        $this->assertStringNotContainsString('private data', (string) json_encode([$list, $job]));
        $this->json($this->data()->failedJob($this->request(['id' => "1' OR 1=1"]), $this->manager, $this->monitor()), 422);
        $this->json($this->data()->failedJob($this->request(['id' => '999']), $this->manager, $this->monitor()), 404);
    }

    public function testAFailedJobCanBeRetriedOnceAndDeletedOnce(): void
    {
        $this->failJobs(2);
        [$second, $first] = $this->manager->failedPage();

        $this->json($this->actions()->retry($this->request(['id' => (string) $first->id])));
        $this->json($this->actions()->retry($this->request(['id' => (string) $first->id])), 409);
        $this->json($this->actions()->forget($this->request(['id' => (string) $second->id])));
        $this->json($this->actions()->forget($this->request(['id' => (string) $second->id])), 404);

        $this->assertSame(1, $this->manager->size());
        $this->assertSame(0, $this->manager->connection()->countFailed());
    }

    public function testManyFailedJobsAreRetriedInBatches(): void
    {
        $this->failJobs(130);
        $this->failJobs(1, 'other');

        $first = $this->json($this->actions()->retryMany($this->request(['queue' => 'default'])));
        $second = $this->json($this->actions()->retryMany($this->request([
            'queue' => 'default', 'after' => $first['next'], 'until' => (string) $first['until'],
        ])));

        $this->assertSame([100, 30, null], [$first['affected'], $second['affected'], $second['next']]);
        $this->assertSame(130, $this->manager->size());
        $this->assertSame(1, $this->manager->connection()->countFailed());
    }

    public function testOnlyOneJobTypeIsRetriedWhenAsked(): void
    {
        $this->failJobs(2);

        $this->assertSame(0, $this->json($this->actions()->retryMany($this->request(['job' => 'App\Other'])))['affected']);
        $this->assertSame(2, $this->json($this->actions()->retryMany($this->request(['job' => FlakyJob::class])))['affected']);
    }

    public function testAQueueCanBeCleared(): void
    {
        $this->manager->pushMany([new FlakyJob(), new FlakyJob()]);
        $this->manager->push((new FlakyJob())->onQueue('other'));

        $this->assertSame(2, $this->json($this->actions()->clear($this->request(['queue' => 'default'])))['affected']);
        $this->assertSame([0, 1], [$this->manager->size(), $this->manager->size('other')]);
        $this->json($this->actions()->clear($this->request()), 422);
    }

    public function testJobsThatFailAfterTheStartAreNotTouched(): void
    {
        $this->failJobs(2);

        $result = $this->json($this->actions()->forgetMany($this->request(['until' => (string) ($this->now - 1)])));

        $this->assertSame(0, $result['affected']);
        $this->assertSame(2, $this->manager->connection()->countFailed());
        $this->json($this->actions()->forgetMany($this->request(['after' => 'nonsense'])), 422);
    }

    public function testHistoryIsPaged(): void
    {
        $entry = new JobEntry('database', 'default', 'App\Mail', 'job', 'processed', 1, 5, 0, null, null, null, 'web:1', 100);
        $this->store()->record([], array_fill(0, 70, $entry));

        $first = $this->json($this->data()->jobs($this->request(), $this->store()));
        $second = $this->json($this->data()->jobs($this->request(['after' => $first['next']]), $this->store()));

        $this->assertCount(50, $first['jobs']);
        $this->assertCount(20, $second['jobs']);
        $this->assertNull($second['next']);
        $this->assertSame([], array_intersect(array_column($first['jobs'], 'id'), array_column($second['jobs'], 'id')));
    }

    public function testMissingTablesAreExplained(): void
    {
        $this->pdo->exec('DROP TABLE cynosure_jobs');

        $this->assertStringContainsString('php pool migrate', $this->json($this->data()->jobs($this->request(), $this->store()), 503)['message']);
    }
}
