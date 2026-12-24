<?php

namespace Doppar\Cynosure\Tests\Console;

use Doppar\Cynosure\Console\PruneCommand;
use Doppar\Cynosure\Recording\JobEntry;
use Doppar\Cynosure\Recording\Tally;
use Doppar\Cynosure\Storage\Store;
use Doppar\Cynosure\Support\Settings;
use Doppar\Cynosure\Tests\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class CommandsTest extends TestCase
{
    public function testPruneUsesTheConfiguredAges(): void
    {
        $this->configure('cynosure', ['retention' => ['finished' => 1, 'failed' => 3]]);
        $this->container->singleton(Store::class, fn(): Store => $this->store());
        $this->container->singleton(Settings::class, static fn(): Settings => Settings::fromConfig());

        $twoHoursAgo = time() - 7200;
        $entry = static fn(string $status, int $at): JobEntry => new JobEntry('database', 'default', 'App\Mail', null, $status, 1, 5, 0, null, null, null, 'web:1', $at);
        $this->store()->record([new Tally('database', 'default', 'App\Mail', $twoHoursAgo - $twoHoursAgo % 60)], [
            $entry(JobEntry::PROCESSED, $twoHoursAgo),
            $entry(JobEntry::RELEASED, $twoHoursAgo),
            $entry(JobEntry::FAILED, $twoHoursAgo),
            $entry(JobEntry::PROCESSED, time()),
        ]);

        $tester = new CommandTester(new PruneCommand());
        $this->assertSame(0, $tester->execute([]));

        $this->assertSame(['processed', 'failed'], array_column($this->store()->history(), 'status'));
        $this->assertCount(1, $this->store()->totals(Store::MINUTE, 0, ['bucket']));
    }
}
