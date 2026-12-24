<?php

namespace Doppar\Cynosure\Tests\Unit;

use Doppar\Authorizer\Authorizer;
use Doppar\Cynosure\Recording\Tally;
use Doppar\Cynosure\Support\Access;
use Doppar\Cynosure\Support\Monitor;
use Doppar\Cynosure\Support\Settings;
use Doppar\Cynosure\Support\ShortCache;
use Doppar\Cynosure\Support\Throughput;
use Doppar\Cynosure\Tests\Support\FakeCache;
use Doppar\Cynosure\Tests\Support\FlakyJob;
use Doppar\Cynosure\Tests\TestCase;
use Phaseolies\Database\Entity\Model;
use PHPUnit\Framework\Attributes\DataProvider;

class SupportTest extends TestCase
{
    public function testAppConfigOnlyHasToNameWhatItChanges(): void
    {
        $this->configure('cynosure', [
            'path' => '/admin/queues/',
            'alerts' => ['rules' => ['wait_time' => 10], 'queues' => ['slow' => ['wait_time' => null]]],
        ]);
        $settings = Settings::fromConfig();

        $this->assertSame('admin/queues', $settings->path());
        $this->assertSame(10, $settings->rulesFor('mail')['wait_time']);
        $this->assertSame(10, $settings->rulesFor('mail')['failed_jobs']);
        $this->assertNull($settings->rulesFor('slow')['wait_time']);
        $this->assertSame(60, $settings->get('history.per_minute'));
        $this->assertSame('none', $settings->get('history.nothing', 'none'));
    }

    /**
     * @param array<string, bool> $abilities
     */
    #[DataProvider('accessCases')]
    public function testAccessIsDeniedUntilTheAppAllowsIt(array $abilities, bool $view, bool $manage): void
    {
        $guard = new Authorizer();
        $guard->resolveUserUsing(static fn(): object => (object) ['id' => 7]);

        foreach ($abilities as $ability => $allowed) {
            $guard->define($ability, static fn(): bool => $allowed);
        }

        $access = new Access($guard, Settings::fromConfig());

        $this->assertSame($view, $access->canView());
        $this->assertSame($manage, $access->canManage());
        $this->assertSame(7, $access->userId());
    }

    /**
     * @return array<string, array{array<string, bool>, bool, bool}>
     */
    public static function accessCases(): array
    {
        return [
            'nothing defined' => [[], false, false],
            'view only' => [['viewQueueMonitor' => true], true, false],
            'both' => [['viewQueueMonitor' => true, 'manageQueueMonitor' => true], true, true],
            'manage without view' => [['manageQueueMonitor' => true], false, false],
            'view denied' => [['viewQueueMonitor' => false, 'manageQueueMonitor' => true], false, false],
        ];
    }

    public function testAnEmptyAbilityNameNeverAllowsAccess(): void
    {
        $this->configure('cynosure', ['abilities' => ['view' => null, 'manage' => '']]);
        $guard = new Authorizer();
        $guard->resolveUserUsing(static fn(): object => (object) ['id' => 1]);

        $this->assertFalse((new Access($guard, Settings::fromConfig()))->canView());
    }

    public function testShortCacheComputesOnceAndSurvivesABrokenCache(): void
    {
        $store = new FakeCache();
        $cache = new ShortCache($store);
        $calls = 0;
        $compute = function () use (&$calls): array {
            return ['calls' => ++$calls];
        };

        $this->assertSame($cache->remember('state', $compute), $cache->remember('state', $compute));
        $this->assertSame([2], array_values($store->ttl));

        $cache->forget('state');
        $this->assertSame(['calls' => 2], $cache->remember('state', $compute));

        $store->isBroken = true;
        $this->assertSame(['calls' => 3], $cache->remember('state', $compute));
    }

    public function testAResultThatWasComputedBeforeAChangeIsNotReused(): void
    {
        $cache = new ShortCache(new FakeCache());
        $old = $cache->remember('state', function () use ($cache): array {
            $cache->forget('state');

            return ['paused' => false];
        });

        $this->assertSame(['paused' => false], $old);
        $this->assertSame(['paused' => true], $cache->remember('state', static fn(): array => ['paused' => true]));
    }

    public function testTheIdOfALoggedInModelIsKnown(): void
    {
        $user = new class extends Model {
            protected $table = 'users';
        };
        $user->id = 12;
        $guard = new Authorizer();
        $guard->resolveUserUsing(static fn(): object => $user);

        $this->assertEquals(12, (new Access($guard, Settings::fromConfig()))->userId());
    }

    /**
     * @param string $range
     */
    #[DataProvider('ranges')]
    public function testThroughputAddsUpToTheSameTotalInEveryRange(string $range): void
    {
        $minute = $this->now - $this->now % 60;

        foreach ([0, 60, 1800] as $age) {
            $tally = new Tally('database', 'default', 'App\Mail', $minute - $age);
            $tally->processed = 2;
            $tally->addRuntime(100);
            $tally->addRuntime(300);
            $tally->addWait(4);
            $this->store()->record([$tally], []);
        }

        $summary = (new Throughput($this->store(), $this->clock()))->summary($range);
        [$length, $step] = Throughput::RANGES[$range];

        $this->assertCount(intdiv($length, $step), $summary['series']);
        $this->assertSame(6, $summary['totals']['processed']);
        $this->assertSame(6, array_sum(array_column($summary['series'], 'processed')));
        $this->assertSame(200.0, $summary['totals']['runtime']);
        $this->assertSame(300, $summary['totals']['runtimeMax']);
        $this->assertSame(4.0, $summary['totals']['wait']);
        $this->assertNull($summary['series'][1]['runtime']);
        $this->assertSame('App\Mail', $summary['jobs'][0]['jobClass']);
    }

    /**
     * @return array<int, array{string}>
     */
    public static function ranges(): array
    {
        return array_map(static fn(string $range): array => [$range], array_keys(Throughput::RANGES));
    }

    public function testARangeIsComparedWithTheSameTimeBefore(): void
    {
        $minute = $this->now - $this->now % 60;

        foreach ([0 => 5, 3600 => 2, 7200 => 9] as $age => $processed) {
            $tally = new Tally('database', 'default', 'App\Mail', $minute - $age);
            $tally->processed = $processed;
            $this->store()->record([$tally], []);
        }

        $throughput = new Throughput($this->store(), $this->clock());

        $this->assertSame([5, 2], [$throughput->summary('1h')['totals']['processed'], $throughput->summary('1h')['previous']['processed']]);
        $this->assertSame(0, $throughput->summary('1h', null, null, 'App\Other')['totals']['processed']);
    }

    public function testMonitorKnowsTheSpeedOfAQueue(): void
    {
        $this->now += 60 - $this->now % 60;
        $tally = new Tally('database', 'emails', 'App\Mail', $this->now - 60);
        $tally->processed = 10;
        $this->store()->record([$tally], []);

        [$database] = (new Monitor($this->queue(), $this->store(), Settings::fromConfig(), $this->clock()))->snapshot();

        $this->assertSame(2.0, $database['queues'][0]['perMinute']);
    }

    public function testMonitorListsQueuesAndKeepsGoingWhenOneConnectionFails(): void
    {
        $this->configure('cynosure', ['connections' => ['database', 'missing']]);
        $queue = $this->queue();
        $queue->push((new FlakyJob())->onQueue('emails'));
        $queue->pause('reports');
        $this->now += 9;

        [$database, $missing] = (new Monitor($queue, $this->store(), Settings::fromConfig(), $this->clock()))->snapshot();

        $this->assertSame(['emails', 'reports'], array_column($database['queues'], 'name'));
        $this->assertSame([1, 9, false, 0], [
            $database['queues'][0]['ready'], $database['queues'][0]['wait'], $database['queues'][0]['paused'], $database['queues'][0]['workers'],
        ]);
        $this->assertTrue($database['queues'][1]['paused']);
        $this->assertNull($database['error']);
        $this->assertNotNull($missing['error']);
    }

    public function testOnlyTheDefaultConnectionIsMonitoredUnlessOthersAreNamed(): void
    {
        $monitor = new Monitor($this->queue(), $this->store(), Settings::fromConfig(), $this->clock());

        $this->assertSame(['database'], $monitor->connections());
    }
}
