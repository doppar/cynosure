<?php

namespace Doppar\Cynosure\Storage;

use Closure;
use Doppar\Cynosure\Recording\JobEntry;
use Doppar\Cynosure\Recording\Tally;
use PDO;
use PDOException;
use Phaseolies\Database\Database;

class Store
{
    public const MINUTE = 60;
    public const HOUR = 3600;

    private const CHUNK = 50;

    private const PRUNE_CHUNK = 1000;

    private const COUNTERS = ['processed', 'failed', 'released', 'lost', 'runtime_total', 'wait_total', 'wait_count'];

    private const MAXIMUMS = ['runtime_max', 'wait_max'];

    /**
     * @param string|null $connection
     */
    public function __construct(private readonly ?string $connection = null) {}

    /**
     * Save counters and history entries together
     *
     * @param array<int, Tally> $tallies
     * @param array<int, JobEntry> $entries
     * @return void
     */
    public function record(array $tallies, array $entries): void
    {
        $rows = [...$this->metricRows($tallies, self::MINUTE), ...$this->metricRows($tallies, self::HOUR)];

        $this->atomically(function () use ($rows, $entries): void {
            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                $this->upsertMetrics($chunk);
            }

            foreach (array_chunk($entries, self::CHUNK) as $chunk) {
                $this->insertEntries($chunk);
            }
        });
    }

    /**
     * Sum the counters since a time, grouped by the given columns
     *
     * @param int $period
     * @param int $since
     * @param array<int, 'bucket'|'connection'|'queue'|'job_class'> $groupBy
     * @param string|null $connection
     * @param string|null $queue
     * @param string|null $jobClass
     * @param int|null $until
     * @return array<int, array<string, mixed>>
     */
    public function totals(
        int $period,
        int $since,
        array $groupBy = [],
        ?string $connection = null,
        ?string $queue = null,
        ?string $jobClass = null,
        ?int $until = null
    ): array {
        $select = [
            ...$groupBy,
            ...array_map(static fn(string $column): string => "COALESCE(SUM({$column}), 0) AS {$column}", self::COUNTERS),
            ...array_map(static fn(string $column): string => "COALESCE(MAX({$column}), 0) AS {$column}", self::MAXIMUMS),
        ];

        $where = ['period = ?', 'bucket >= ?'];
        $params = [$period, $since];

        if ($until !== null) {
            $where[] = 'bucket < ?';
            $params[] = $until;
        }

        $this->narrow($where, $params, ['connection' => $connection, 'queue' => $queue, 'job_class' => $jobClass]);

        $sql = 'SELECT ' . implode(', ', $select) . ' FROM cynosure_metrics WHERE ' . implode(' AND ', $where);

        if ($groupBy !== []) {
            $sql .= ' GROUP BY ' . implode(', ', $groupBy);
        }

        return array_map(function (array $row): array {
            foreach (['bucket', ...self::COUNTERS, ...self::MAXIMUMS] as $column) {
                if (isset($row[$column])) {
                    $row[$column] = (int) $row[$column];
                }
            }

            return $row;
        }, $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Get one page of the job history, newest first
     *
     * @param array{status?: string|null, connection?: string|null, queue?: string|null, job_class?: string|null, search?: string|null} $filters
     * @param int|null $before
     * @param int $limit
     * @return array<int, array<string, mixed>>
     */
    public function history(array $filters = [], ?int $before = null, int $limit = 50): array
    {
        $where = [];
        $params = [];

        $this->narrow($where, $params, [
            'status' => $filters['status'] ?? null,
            'connection' => $filters['connection'] ?? null,
            'queue' => $filters['queue'] ?? null,
            'job_class' => $filters['job_class'] ?? null,
        ]);

        if (isset($filters['search'])) {
            $classes = $this->jobClassesLike($filters['search']);
            $where[] = '(job_id = ?' . ($classes === [] ? '' : ' OR job_class IN (' . implode(', ', array_fill(0, count($classes), '?')) . ')') . ')';
            array_push($params, $filters['search'], ...$classes);
        }

        if ($before !== null) {
            $where[] = 'id < ?';
            $params[] = $before;
        }

        $sql = 'SELECT * FROM cynosure_jobs'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY id DESC LIMIT ' . $limit;

        return $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Find the job types whose name contains a text
     *
     * @param string $search
     * @param int $limit
     * @return array<int, string>
     */
    private function jobClassesLike(string $search, int $limit = 100): array
    {
        return array_map('strval', $this->run(
            "SELECT DISTINCT job_class FROM cynosure_metrics WHERE period = ? AND LOWER(job_class) LIKE ? ESCAPE '!' LIMIT " . $limit,
            [self::HOUR, '%' . strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%']
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Group the failed jobs of the history by their reason, most frequent first
     *
     * @param int $since
     * @param string|null $connection
     * @param string|null $queue
     * @param string|null $jobClass
     * @param int $limit
     * @return array<int, array<string, mixed>>
     */
    public function failureReasons(
        int $since,
        ?string $connection = null,
        ?string $queue = null,
        ?string $jobClass = null,
        int $limit = 8
    ): array {
        $where = ['status = ?', 'finished_at >= ?'];
        $params = [JobEntry::FAILED, $since];

        $this->narrow($where, $params, ['connection' => $connection, 'queue' => $queue, 'job_class' => $jobClass]);

        $groups = 'SELECT connection, job_class, exception_class, COUNT(*) AS failures, MAX(id) AS last_id FROM cynosure_jobs WHERE '
            . implode(' AND ', $where) . ' GROUP BY connection, job_class, exception_class';

        return $this->run(
            "SELECT reasons.*, last_job.message, last_job.finished_at FROM ({$groups}) reasons"
            . ' JOIN cynosure_jobs last_job ON last_job.id = reasons.last_id'
            . ' ORDER BY reasons.failures DESC, reasons.last_id DESC LIMIT ' . $limit,
            $params
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Remember how many jobs are waiting in each queue
     *
     * @param array<int, array{connection: string, queue: string, waiting: int}> $queues
     * @param int $now
     * @return void
     */
    public function recordBacklog(array $queues, int $now): void
    {
        $bucket = $now - $now % self::MINUTE;

        foreach (array_chunk($queues, self::CHUNK) as $chunk) {
            $this->insert(
                'cynosure_backlog',
                array_map(static fn(array $queue): array => [
                    'series' => md5($queue['connection'] . "\0" . $queue['queue']),
                    'bucket' => $bucket,
                    ...$queue,
                ], $chunk),
                $this->isMysql()
                    ? ' ON DUPLICATE KEY UPDATE waiting = VALUES(waiting)'
                    : ' ON CONFLICT (bucket, series) DO UPDATE SET waiting = excluded.waiting'
            );
        }
    }

    /**
     * Get the highest number of waiting jobs in each step of time
     *
     * @param int $since
     * @param int $step
     * @param string|null $connection
     * @param string|null $queue
     * @return array<int, int>
     */
    public function backlog(int $since, int $step, ?string $connection = null, ?string $queue = null): array
    {
        $where = ['bucket >= ?'];
        $params = [$since];

        $this->narrow($where, $params, ['connection' => $connection, 'queue' => $queue]);

        $minutes = 'SELECT bucket, SUM(waiting) AS waiting FROM cynosure_backlog WHERE ' . implode(' AND ', $where) . ' GROUP BY bucket';
        $rows = $this->run(
            "SELECT bucket - bucket % {$step} AS started_at, MAX(waiting) AS waiting FROM ({$minutes}) minutes GROUP BY bucket - bucket % {$step} ORDER BY started_at",
            $params
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map('intval', array_column($rows, 'waiting', 'started_at'));
    }

    /**
     * Open an alert, unless the same one is open already
     *
     * @param string $key
     * @param string $rule
     * @param string $connection
     * @param string|null $queue
     * @param string $message
     * @param int $now
     * @return bool
     */
    public function openAlert(string $key, string $rule, string $connection, ?string $queue, string $message, int $now): bool
    {
        $mysql = $this->isMysql();
        $sql = ($mysql ? 'INSERT IGNORE' : 'INSERT')
            . ' INTO cynosure_alerts (open_key, rule, connection, queue, message, opened_at, notified_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
            . ($mysql ? '' : ' ON CONFLICT (open_key) DO NOTHING');

        return $this->run($sql, [$key, $rule, $connection, $queue, $message, $now, $now])->rowCount() === 1;
    }

    /**
     * Update an open alert and claim the right to send a reminder for it
     *
     * @param string $key
     * @param string $message
     * @param int $notifiedBefore
     * @param int $now
     * @return bool
     */
    public function claimReminder(string $key, string $message, int $notifiedBefore, int $now): bool
    {
        return $this->run(
            'UPDATE cynosure_alerts SET message = ?, notified_at = ? WHERE open_key = ? AND notified_at < ?',
            [$message, $now, $key, $notifiedBefore]
        )->rowCount() === 1;
    }

    /**
     * Let the next check notify again, because sending failed
     *
     * @param string $key
     * @return void
     */
    public function releaseReminder(string $key): void
    {
        $this->run('UPDATE cynosure_alerts SET notified_at = 0 WHERE open_key = ?', [$key]);
    }

    /**
     * Close an open alert
     *
     * @param string $key
     * @param int $now
     * @return bool
     */
    public function resolveAlert(string $key, int $now): bool
    {
        return $this->run(
            'UPDATE cynosure_alerts SET open_key = NULL, resolved_at = ? WHERE open_key = ?',
            [$now, $key]
        )->rowCount() === 1;
    }

    /**
     * Get the alerts that are still open
     *
     * @return array<int, array<string, mixed>>
     */
    public function openAlerts(): array
    {
        return $this->run('SELECT * FROM cynosure_alerts WHERE resolved_at IS NULL ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Get the alerts that were closed most recently
     *
     * @param int $limit
     * @return array<int, array<string, mixed>>
     */
    public function resolvedAlerts(int $limit = 50): array
    {
        return $this->run(
            'SELECT * FROM cynosure_alerts WHERE resolved_at IS NOT NULL ORDER BY resolved_at DESC, id DESC LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Delete history entries with one of the given statuses
     *
     * @param array<int, string> $statuses
     * @param int $before
     * @return int
     */
    public function pruneHistory(array $statuses, int $before): int
    {
        $marks = implode(', ', array_fill(0, count($statuses), '?'));

        return $this->deleteInChunks('cynosure_jobs', "status IN ({$marks}) AND finished_at < ?", [...$statuses, $before]);
    }

    /**
     * Delete the counters of a period
     *
     * @param int $period
     * @param int $before
     * @return int
     */
    public function pruneMetrics(int $period, int $before): int
    {
        return $this->deleteInChunks('cynosure_metrics', 'period = ? AND bucket < ?', [$period, $before]);
    }

    /**
     * Delete closed alerts
     *
     * @param int $before
     * @return int
     */
    public function pruneAlerts(int $before): int
    {
        return $this->deleteInChunks('cynosure_alerts', 'resolved_at < ?', [$before]);
    }

    /**
     * Delete the numbers of waiting jobs
     *
     * @param int $before
     * @return int
     */
    public function pruneBacklog(int $before): int
    {
        return $this->deleteInChunks('cynosure_backlog', 'bucket < ?', [$before]);
    }

    /**
     * Add a condition for every column that has a value
     *
     * @param array<int, string> $where
     * @param array<int, int|string> $params
     * @param array<string, string|null> $columns
     * @return void
     */
    private function narrow(array &$where, array &$params, array $columns): void
    {
        foreach ($columns as $column => $value) {
            if ($value !== null) {
                $where[] = "{$column} = ?";
                $params[] = $value;
            }
        }
    }

    /**
     * Turn counters into rows of one period, in the order every worker locks them
     *
     * @param array<int, Tally> $tallies
     * @param int $period
     * @return array<int, array<string, int|string>>
     */
    private function metricRows(array $tallies, int $period): array
    {
        $rows = [];

        foreach ($tallies as $tally) {
            $series = md5(implode("\0", [$tally->connection, $tally->queue, $tally->jobClass]));
            $bucket = $tally->minute - $tally->minute % $period;
            $key = "{$series}-{$bucket}";

            $rows[$key] ??= [
                'series' => $series,
                'period' => $period,
                'bucket' => $bucket,
                'connection' => $tally->connection,
                'queue' => $tally->queue,
                'job_class' => $tally->jobClass,
                ...array_fill_keys([...self::COUNTERS, ...self::MAXIMUMS], 0),
            ];

            $rows[$key]['processed'] += $tally->processed;
            $rows[$key]['failed'] += $tally->failed;
            $rows[$key]['released'] += $tally->released;
            $rows[$key]['lost'] += $tally->lost;
            $rows[$key]['runtime_total'] += $tally->runtimeTotal;
            $rows[$key]['wait_total'] += $tally->waitTotal;
            $rows[$key]['wait_count'] += $tally->waitCount;
            $rows[$key]['runtime_max'] = max($rows[$key]['runtime_max'], $tally->runtimeMax);
            $rows[$key]['wait_max'] = max($rows[$key]['wait_max'], $tally->waitMax);
        }

        ksort($rows);

        return array_values($rows);
    }

    /**
     * Add counters to their rows, creating the rows that do not exist
     *
     * @param array<int, array<string, int|string>> $rows
     * @return void
     */
    private function upsertMetrics(array $rows): void
    {
        $mysql = $this->isMysql();
        $updates = [];

        foreach (self::COUNTERS as $column) {
            $updates[] = $mysql
                ? "{$column} = {$column} + VALUES({$column})"
                : "{$column} = cynosure_metrics.{$column} + excluded.{$column}";
        }

        foreach (self::MAXIMUMS as $column) {
            $updates[] = $mysql
                ? "{$column} = GREATEST({$column}, VALUES({$column}))"
                : "{$column} = CASE WHEN excluded.{$column} > cynosure_metrics.{$column} THEN excluded.{$column} ELSE cynosure_metrics.{$column} END";
        }

        $this->insert(
            'cynosure_metrics',
            $rows,
            ($mysql ? ' ON DUPLICATE KEY UPDATE ' : ' ON CONFLICT (series, period, bucket) DO UPDATE SET ') . implode(', ', $updates)
        );
    }

    /**
     * Add entries to the job history
     *
     * @param array<int, JobEntry> $entries
     * @return void
     */
    private function insertEntries(array $entries): void
    {
        $this->insert('cynosure_jobs', array_map(static fn(JobEntry $entry): array => [
            'connection' => $entry->connection,
            'queue' => $entry->queue,
            'job_class' => $entry->jobClass,
            'job_id' => $entry->jobId,
            'status' => $entry->status,
            'attempt' => $entry->attempt,
            'runtime' => $entry->runtime,
            'waited' => $entry->waited,
            'failed_id' => $entry->failedId,
            'exception_class' => $entry->exceptionClass,
            'message' => $entry->message,
            'worker' => $entry->worker,
            'finished_at' => $entry->finishedAt,
        ], $entries));
    }

    /**
     * Insert several rows with one statement
     *
     * @param string $table
     * @param array<int, array<string, int|string|null>> $rows
     * @param string $suffix
     * @return void
     */
    private function insert(string $table, array $rows, string $suffix = ''): void
    {
        $columns = array_keys($rows[0]);
        $marks = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';

        $this->run(
            "INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES ' . implode(', ', array_fill(0, count($rows), $marks)) . $suffix,
            array_merge(...array_map('array_values', $rows))
        );
    }

    /**
     * Delete matching rows a thousand at a time, so that workers are never locked out for long
     *
     * @param string $table
     * @param string $where
     * @param array<int, int|string> $params
     * @return int
     */
    private function deleteInChunks(string $table, string $where, array $params): int
    {
        $deleted = 0;

        do {
            $ids = $this->run("SELECT id FROM {$table} WHERE {$where} LIMIT " . self::PRUNE_CHUNK, $params)->fetchAll(PDO::FETCH_COLUMN);

            if ($ids !== []) {
                $marks = implode(', ', array_fill(0, count($ids), '?'));
                $deleted += $this->run("DELETE FROM {$table} WHERE id IN ({$marks})", array_map('intval', $ids))->rowCount();
            }
        } while (count($ids) === self::PRUNE_CHUNK);

        return $deleted;
    }

    /**
     * Run the callback in a transaction and repeat it when workers block each other
     *
     * @param Closure(): void $callback
     * @return void
     */
    private function atomically(Closure $callback): void
    {
        $pdo = $this->pdo();

        if ($pdo->inTransaction()) {
            $callback();

            return;
        }

        for ($attempt = 1;; $attempt++) {
            $pdo->beginTransaction();

            try {
                $callback();
                $pdo->commit();

                return;
            } catch (\Throwable $e) {
                $this->rollBack($pdo);

                if ($attempt >= 3 || !$this->isDeadlock($e)) {
                    throw $e;
                }

                usleep(random_int(5, 50) * 1000);
            }
        }
    }

    /**
     * Undo a transaction, unless the database did so already
     *
     * @param PDO $pdo
     * @return void
     */
    private function rollBack(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    /**
     * Determine if the database gave up because of another transaction
     *
     * @param \Throwable $e
     * @return bool
     */
    private function isDeadlock(\Throwable $e): bool
    {
        return $e instanceof PDOException && in_array((string) $e->getCode(), ['40001', '40P01'], true);
    }

    /**
     * Execute a statement with typed bindings
     *
     * @param string $sql
     * @param array<int, int|string|null> $params
     * @return \PDOStatement
     */
    private function run(string $sql, array $params = []): \PDOStatement
    {
        try {
            $statement = $this->pdo()->prepare($sql);

            foreach ($params as $index => $value) {
                $type = match (true) {
                    is_int($value) => PDO::PARAM_INT,
                    $value === null => PDO::PARAM_NULL,
                    default => PDO::PARAM_STR,
                };

                $statement->bindValue($index + 1, $value, $type);
            }

            $statement->execute();

            return $statement;
        } catch (PDOException $e) {
            if (in_array((string) $e->getCode(), ['42S02', '42P01'], true) || str_contains($e->getMessage(), 'no such table')) {
                throw new MissingTables($e);
            }

            throw $e;
        }
    }

    /**
     * Determine if the tables live in MySQL
     *
     * @return bool
     */
    private function isMysql(): bool
    {
        return $this->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /**
     * Get the database handle
     *
     * @return PDO
     */
    private function pdo(): PDO
    {
        return Database::getPdoInstance($this->connection);
    }
}
