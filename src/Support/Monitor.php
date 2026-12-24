<?php

namespace Doppar\Cynosure\Support;

use Closure;
use Doppar\Cynosure\Storage\Store;
use Doppar\Queue\QueueManager;
use Doppar\Queue\Support\WorkerRecord;

class Monitor
{
    /**
     * @param QueueManager $queue
     * @param Store $store
     * @param Settings $settings
     * @param Closure(): int $clock
     */
    public function __construct(
        private readonly QueueManager $queue,
        private readonly Store $store,
        private readonly Settings $settings,
        private readonly Closure $clock,
    ) {}

    /**
     * Get the names of the connections to monitor
     *
     * @return array<int, string>
     */
    public function connections(): array
    {
        $names = array_filter((array) $this->settings->get('connections'));

        return array_values(array_map('strval', $names === [] ? [$this->queue->getDefaultConnection()] : $names));
    }

    /**
     * Get the state of every connection, with an error for those that cannot be read
     *
     * @return array<int, array{name: string, error: string|null, failed: int, queues: array<int, array<string, mixed>>, workers: array<int, array<string, mixed>>}>
     */
    public function snapshot(): array
    {
        return array_map(function (string $name): array {
            try {
                return $this->inspect($name);
            } catch (\Throwable $e) {
                return ['name' => $name, 'error' => $e->getMessage(), 'failed' => 0, 'queues' => [], 'workers' => []];
            }
        }, $this->connections());
    }

    /**
     * Read one connection
     *
     * @param string $name
     * @return array{name: string, error: null, failed: int, queues: array<int, array<string, mixed>>, workers: array<int, array<string, mixed>>}
     */
    private function inspect(string $name): array
    {
        $now = ($this->clock)();
        $driver = $this->queue->connection($name);
        $workers = $this->queue->workers($name);
        $paused = $this->queue->pausedQueues($name);
        $running = [];

        foreach ($workers as $worker) {
            if ($worker->status($now) !== WorkerRecord::LOST) {
                foreach ($worker->queues as $queue) {
                    $running[$queue] = ($running[$queue] ?? 0) + 1;
                }
            }
        }

        $since = $now - $now % 60 - 300;
        $finished = [];

        foreach ($this->store->totals(Store::MINUTE, $since, ['queue'], $name) as $row) {
            $finished[$row['queue']] = $row['processed'] + $row['failed'];
        }

        $recent = array_column($this->store->totals(Store::HOUR, $now - 86400, ['queue'], $name), 'queue');
        $queues = array_unique(array_map('strval', [...$driver->queues(), ...$paused, ...array_keys($running), ...$recent]));
        sort($queues);

        return [
            'name' => $name,
            'error' => null,
            'failed' => $driver->countFailed(),
            'queues' => array_map(fn(string $queue): array => [
                'name' => $queue,
                ...$driver->stats($queue),
                'wait' => $this->queue->waitTime($queue, $name),
                'paused' => in_array($queue, $paused, true),
                'workers' => $running[$queue] ?? 0,
                'perMinute' => round(($finished[$queue] ?? 0) * 60 / ($now - $since), 1),
            ], $queues),
            'workers' => array_map(static fn(WorkerRecord $worker): array => [
                'id' => $worker->id,
                'host' => $worker->host,
                'pid' => $worker->pid,
                'queues' => $worker->queues,
                'status' => $worker->status($now),
                'startedAt' => $worker->startedAt,
                'lastSeenAt' => $worker->lastSeenAt,
                'processed' => $worker->processed,
                'failed' => $worker->failed,
                'memory' => $worker->memory,
                'jobClass' => $worker->jobClass,
                'jobQueue' => $worker->jobQueue,
                'jobStartedAt' => $worker->jobStartedAt,
            ], $workers),
        ];
    }
}
