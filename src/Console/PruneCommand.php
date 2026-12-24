<?php

namespace Doppar\Cynosure\Console;

use Doppar\Cynosure\Recording\JobEntry;
use Doppar\Cynosure\Storage\Store;
use Doppar\Cynosure\Support\Settings;
use Phaseolies\Console\Schedule\Command;

class PruneCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $name = 'cynosure:prune';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete old job history, counters and alerts';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $store = app(Store::class);
        $settings = app(Settings::class);
        $before = static fn(string $kind): int => time() - max(1, (int) $settings->get("retention.{$kind}", 24)) * 3600;

        try {
            $deleted = $store->pruneHistory([JobEntry::PROCESSED, JobEntry::RELEASED], $before('finished'))
                + $store->pruneHistory([JobEntry::FAILED, JobEntry::LOST], $before('failed'))
                + $store->pruneMetrics(Store::MINUTE, $before('minutes'))
                + $store->pruneMetrics(Store::HOUR, $before('hours'))
                + $store->pruneBacklog($before('backlog'))
                + $store->pruneAlerts($before('alerts'));
        } catch (\Throwable $e) {
            $this->error('✖ ' . $e->getMessage());

            return Command::FAILURE;
        }

        $this->info("✔ Deleted {$deleted} old records.");

        return Command::SUCCESS;
    }
}
