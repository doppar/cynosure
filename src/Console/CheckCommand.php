<?php

namespace Doppar\Cynosure\Console;

use Doppar\Cynosure\Alerts\AlertChecker;
use Phaseolies\Console\Schedule\Command;

class CheckCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $name = 'cynosure:check';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Look for queue problems and send alerts';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        try {
            $result = app(AlertChecker::class)->check();
        } catch (\Throwable $e) {
            $this->error('✖ ' . $e->getMessage());

            return Command::FAILURE;
        }

        foreach ($result['open'] as $problem) {
            $this->error("✖ [{$problem->connection}] {$problem->message}");
        }

        if ($result['open'] === []) {
            $this->info('✔ No queue problems found.');
        }

        return Command::SUCCESS;
    }
}
