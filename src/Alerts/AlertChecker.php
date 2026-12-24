<?php

namespace Doppar\Cynosure\Alerts;

use Closure;
use Doppar\Cynosure\Signals\AlertRaised;
use Doppar\Cynosure\Signals\AlertResolved;
use Doppar\Cynosure\Storage\Store;
use Doppar\Cynosure\Support\Monitor;
use Doppar\Cynosure\Support\Settings;
use Doppar\Queue\Support\WorkerRecord;

class AlertChecker
{
    /**
     * @param Monitor $monitor
     * @param Store $store
     * @param Settings $settings
     * @param Closure(): int $clock
     * @param Announcer $announcer
     */
    public function __construct(
        private readonly Monitor $monitor,
        private readonly Store $store,
        private readonly Settings $settings,
        private readonly Closure $clock,
        private readonly Announcer $announcer,
    ) {}

    /**
     * Check every queue and announce what changed
     *
     * @return array{open: array<int, Problem>, raised: int, resolved: int}
     */
    public function check(): array
    {
        $now = ($this->clock)();
        $snapshot = $this->monitor->snapshot();
        $this->rememberBacklog($snapshot, $now);
        $problems = [];

        foreach ($snapshot as $connection) {
            foreach ($this->problemsOf($connection, $now) as $problem) {
                $problems[$problem->key()] = $problem;
            }
        }

        $raised = 0;
        $unsent = array_column(
            array_filter($this->store->openAlerts(), static fn(array $alert): bool => (int) $alert['notified_at'] === 0),
            'open_key'
        );

        foreach ($problems as $key => $problem) {
            $raised += $this->raise($key, $problem, $now, in_array($key, $unsent, true)) ? 1 : 0;
        }

        $broken = array_column(array_filter($snapshot, static fn(array $connection): bool => $connection['error'] !== null), 'name');

        return [
            'open' => array_values($problems),
            'raised' => $raised,
            'resolved' => $this->resolveOthers($problems, $broken, $now),
        ];
    }

    /**
     * Find the problems of one connection
     *
     * @param array{name: string, error: string|null, failed: int, queues: array<int, array<string, mixed>>, workers: array<int, array<string, mixed>>} $connection
     * @param int $now
     * @return array<int, Problem>
     */
    private function problemsOf(array $connection, int $now): array
    {
        $name = $connection['name'];

        if ($connection['error'] !== null) {
            return [new Problem(Problem::UNREACHABLE, $name, null, "The queue connection [{$name}] cannot be read: {$connection['error']}")];
        }

        $problems = [];

        foreach ($connection['queues'] as $queue) {
            $problems[] = $this->waitingProblem($name, $queue);
            $problems[] = $this->crowdedProblem($name, $queue);
            $problems[] = $this->failingProblem($name, $queue['name'], $now);
        }

        foreach ($connection['workers'] as $worker) {
            $queue = $worker['jobQueue'] ?? 'default';

            if ($worker['status'] === WorkerRecord::STALLED && !empty($this->settings->rulesFor($queue)['stalled_worker'])) {
                $problems[] = new Problem(
                    Problem::STALLED_WORKER,
                    $name,
                    $queue,
                    "Worker {$worker['host']}:{$worker['pid']} runs {$worker['jobClass']} for longer than its lease. Another worker may start the same job."
                );
            }
        }

        return array_values(array_filter($problems));
    }

    /**
     * Report a queue whose next job waits for too long
     *
     * @param string $connection
     * @param array<string, mixed> $queue
     * @return Problem|null
     */
    private function waitingProblem(string $connection, array $queue): ?Problem
    {
        $rules = $this->settings->rulesFor($queue['name']);
        $wait = $queue['wait'];

        if ($wait === null || $queue['paused']) {
            return null;
        }

        if ($queue['workers'] === 0 && isset($rules['without_worker']) && $wait >= (int) $rules['without_worker']) {
            return new Problem(
                Problem::WITHOUT_WORKER,
                $connection,
                $queue['name'],
                "No worker is running for the queue [{$queue['name']}]. {$queue['ready']} jobs are ready, the next one for {$wait} seconds."
            );
        }

        if (isset($rules['wait_time']) && $wait >= (int) $rules['wait_time']) {
            return new Problem(
                Problem::WAIT_TIME,
                $connection,
                $queue['name'],
                "The next job of the queue [{$queue['name']}] has been waiting for {$wait} seconds. {$queue['ready']} jobs are ready."
            );
        }

        return null;
    }

    /**
     * Report a queue with too many jobs that are ready to run
     *
     * @param string $connection
     * @param array<string, mixed> $queue
     * @return Problem|null
     */
    private function crowdedProblem(string $connection, array $queue): ?Problem
    {
        $limit = $this->settings->rulesFor($queue['name'])['waiting_jobs'] ?? null;

        if ($limit === null || $queue['paused'] || $queue['ready'] < max(1, (int) $limit)) {
            return null;
        }

        return new Problem(
            Problem::WAITING_JOBS,
            $connection,
            $queue['name'],
            "{$queue['ready']} jobs are waiting in the queue [{$queue['name']}]."
        );
    }

    /**
     * Save the number of waiting jobs for the chart of the dashboard
     *
     * @param array<int, array{name: string, error: string|null, failed: int, queues: array<int, array<string, mixed>>, workers: array<int, array<string, mixed>>}> $snapshot
     * @param int $now
     * @return void
     */
    private function rememberBacklog(array $snapshot, int $now): void
    {
        $queues = [];

        foreach ($snapshot as $connection) {
            foreach ($connection['queues'] as $queue) {
                $queues[] = ['connection' => $connection['name'], 'queue' => $queue['name'], 'waiting' => (int) $queue['ready']];
            }
        }

        $this->store->recordBacklog($queues, $now);
    }

    /**
     * Report a queue with too many failed jobs in a short time
     *
     * @param string $connection
     * @param string $queue
     * @param int $now
     * @return Problem|null
     */
    private function failingProblem(string $connection, string $queue, int $now): ?Problem
    {
        $rules = $this->settings->rulesFor($queue);

        if (!isset($rules['failed_jobs'])) {
            return null;
        }

        $minutes = max(1, (int) ($rules['failed_minutes'] ?? 5));
        $failed = $this->store->totals(Store::MINUTE, $now - $minutes * 60, [], $connection, $queue)[0]['failed'] ?? 0;

        if ($failed < (int) $rules['failed_jobs']) {
            return null;
        }

        return new Problem(
            Problem::FAILED_JOBS,
            $connection,
            $queue,
            "{$failed} jobs of the queue [{$queue}] failed in the last {$minutes} minutes."
        );
    }

    /**
     * Announce a problem that is new, or whose reminder is due
     *
     * @param string $key
     * @param Problem $problem
     * @param int $now
     * @param bool $mailFailed
     * @return bool
     */
    private function raise(string $key, Problem $problem, int $now, bool $mailFailed): bool
    {
        $isNew = $this->store->openAlert($key, $problem->rule, $problem->connection, $problem->queue, $problem->message, $now);
        $remindAfter = (int) $this->settings->get('alerts.remind_after', 60) * 60;
        $notifiedBefore = $remindAfter > 0 ? $now - $remindAfter + 1 : 1;

        if (!$isNew && !$this->store->claimReminder($key, $problem->message, $notifiedBefore, $now)) {
            return false;
        }

        if (!$mailFailed) {
            $this->announcer->emit(new AlertRaised($problem, !$isNew));
        }

        if (!$this->announcer->send(new AlertRaised($problem, !$isNew && !$mailFailed))) {
            $this->store->releaseReminder($key);
        }

        return true;
    }

    /**
     * Close the alerts whose problem is gone
     *
     * @param array<string, Problem> $problems
     * @param array<int, string> $broken
     * @param int $now
     * @return int
     */
    private function resolveOthers(array $problems, array $broken, int $now): int
    {
        $resolved = 0;

        foreach ($this->store->openAlerts() as $alert) {
            $unknown = in_array($alert['connection'], $broken, true);

            if (isset($problems[$alert['open_key']]) || $unknown || !$this->store->resolveAlert($alert['open_key'], $now)) {
                continue;
            }

            $resolved++;
            $signal = new AlertResolved(new Problem($alert['rule'], $alert['connection'], $alert['queue'], $alert['message']));
            $this->announcer->emit($signal);
            $this->announcer->send($signal);
        }

        return $resolved;
    }
}
