<?php

namespace Doppar\Cynosure\Support;

use Closure;
use Doppar\Cynosure\Storage\Store;

class Throughput
{
    /**
     * Seconds covered, seconds per column of the chart, and the counters to read
     *
     * @var array<string, array{int, int, int}>
     */
    public const RANGES = [
        '1h' => [3600, 60, Store::MINUTE],
        '6h' => [21600, 300, Store::MINUTE],
        '24h' => [86400, 1800, Store::MINUTE],
        '7d' => [604800, 10800, Store::HOUR],
        '30d' => [2592000, 43200, Store::HOUR],
    ];

    /**
     * @param Store $store
     * @param Closure(): int $clock
     */
    public function __construct(
        private readonly Store $store,
        private readonly Closure $clock,
    ) {}

    /**
     * Get the totals, the chart and the busiest jobs of a range
     *
     * @param string $range
     * @param string|null $connection
     * @param string|null $queue
     * @param string|null $jobClass
     * @return array{range: string, step: int, totals: array<string, int|float|null>, previous: array<string, int|float|null>, series: array<int, array<string, int|float|null>>, jobs: array<int, array<string, mixed>>, errors: array<int, array<string, mixed>>}
     */
    public function summary(string $range, ?string $connection = null, ?string $queue = null, ?string $jobClass = null): array
    {
        [$length, $step, $period] = self::RANGES[$range];
        $now = ($this->clock)();
        $since = $now - $now % $step - $length + $step;
        $columns = [];

        for ($at = $since; $at <= $now; $at += $step) {
            $columns[$at] = [];
        }

        foreach ($this->store->totals($period, $since, ['bucket'], $connection, $queue, $jobClass) as $row) {
            $at = $since + intdiv($row['bucket'] - $since, $step) * $step;

            if (isset($columns[$at])) {
                $columns[$at] = $this->add($columns[$at], $row);
            }
        }

        $jobs = array_map(
            fn(array $row): array => ['jobClass' => $row['job_class'], ...$this->describe($row)],
            $this->store->totals($period, $since, ['job_class'], $connection, $queue, $jobClass)
        );

        usort($jobs, static fn(array $a, array $b): int => [$b['processed'] + $b['failed'], $a['jobClass']] <=> [$a['processed'] + $a['failed'], $b['jobClass']]);

        $previous = $this->store->totals($period, $since - $length, [], $connection, $queue, $jobClass, $now - $length + 1)[0] ?? [];
        $backlog = $jobClass === null ? $this->store->backlog($since, $step, $connection, $queue) : [];

        return [
            'range' => $range,
            'step' => $step,
            'totals' => $this->describe(array_reduce($columns, $this->add(...), [])),
            'previous' => $this->describe($previous),
            'series' => array_map(fn(int $at): array => [
                'at' => $at,
                ...$this->describe($columns[$at]),
                'waiting' => $backlog[$at] ?? null,
            ], array_keys($columns)),
            'jobs' => array_slice($jobs, 0, 100),
            'errors' => array_map(static fn(array $row): array => [
                'connection' => $row['connection'],
                'jobClass' => $row['job_class'],
                'exceptionClass' => $row['exception_class'],
                'message' => $row['message'],
                'failures' => (int) $row['failures'],
                'lastAt' => (int) $row['finished_at'],
            ], $this->store->failureReasons($since, $connection, $queue, $jobClass)),
        ];
    }

    /**
     * Add two rows of counters
     *
     * @param array<string, mixed> $sum
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function add(array $sum, array $row): array
    {
        foreach (['processed', 'failed', 'released', 'lost', 'runtime_total', 'wait_total', 'wait_count'] as $column) {
            $sum[$column] = ($sum[$column] ?? 0) + ($row[$column] ?? 0);
        }

        foreach (['runtime_max', 'wait_max'] as $column) {
            $sum[$column] = max($sum[$column] ?? 0, $row[$column] ?? 0);
        }

        return $sum;
    }

    /**
     * Turn counters into the numbers shown to people
     *
     * @param array<string, mixed> $row
     * @return array<string, int|float|null>
     */
    private function describe(array $row): array
    {
        $processed = $row['processed'] ?? 0;
        $waited = $row['wait_count'] ?? 0;

        return [
            'processed' => $processed,
            'failed' => $row['failed'] ?? 0,
            'released' => $row['released'] ?? 0,
            'lost' => $row['lost'] ?? 0,
            'runtime' => $processed > 0 ? round($row['runtime_total'] / $processed, 1) : null,
            'runtimeMax' => $processed > 0 ? $row['runtime_max'] : null,
            'wait' => $waited > 0 ? round($row['wait_total'] / $waited, 1) : null,
            'waitMax' => $waited > 0 ? $row['wait_max'] : null,
        ];
    }
}
