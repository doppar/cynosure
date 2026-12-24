<?php

namespace Doppar\Cynosure\Http;

use Doppar\Cynosure\Recording\JobEntry;
use Doppar\Cynosure\Storage\Store;
use Doppar\Cynosure\Support\Monitor;
use Doppar\Cynosure\Support\ShortCache;
use Doppar\Cynosure\Support\Throughput;
use Doppar\Queue\QueueManager;
use Doppar\Queue\Support\FailedJobRecord;
use Phaseolies\Http\Exceptions\HttpException;
use Phaseolies\Http\Request;
use Phaseolies\Http\Response\JsonResponse;

class DataController extends Controller
{
    private const PAGE = 50;

    /**
     * Get the state of every queue and worker, and the number of open alerts
     *
     * @param Monitor $monitor
     * @param Store $store
     * @param ShortCache $cache
     * @return JsonResponse
     */
    public function state(Monitor $monitor, Store $store, ShortCache $cache): JsonResponse
    {
        return $this->answer(fn(): array => $cache->remember('state', fn(): array => [
            'now' => time(),
            'connections' => $monitor->snapshot(),
            'alerts' => count($store->openAlerts()),
        ]));
    }

    /**
     * Get the numbers of a time range
     *
     * @param Request $request
     * @param Throughput $throughput
     * @param ShortCache $cache
     * @return JsonResponse
     */
    public function throughput(Request $request, Throughput $throughput, ShortCache $cache): JsonResponse
    {
        $range = $this->text($request, 'range');
        $range = isset(Throughput::RANGES[$range ?? '']) ? (string) $range : '1h';
        $connection = $this->text($request, 'connection');
        $queue = $this->text($request, 'queue');
        $job = $this->text($request, 'job');

        return $this->answer(fn(): array => $cache->remember(
            implode("\0", ['throughput', $range, $connection ?? '', $queue ?? '', $job ?? '']),
            fn(): array => $throughput->summary($range, $connection, $queue, $job)
        ));
    }

    /**
     * Get one page of the job history
     *
     * @param Request $request
     * @param Store $store
     * @return JsonResponse
     */
    public function jobs(Request $request, Store $store): JsonResponse
    {
        return $this->answer(function () use ($request, $store): array {
            $status = $this->text($request, 'status');
            $before = $this->text($request, 'after');

            $rows = $store->history([
                'status' => in_array($status, JobEntry::STATUSES, true) ? $status : null,
                'connection' => $this->text($request, 'connection'),
                'queue' => $this->text($request, 'queue'),
                'job_class' => $this->text($request, 'job'),
                'search' => $this->text($request, 'search'),
            ], $before !== null && ctype_digit($before) ? (int) $before : null, self::PAGE + 1);

            $page = array_slice($rows, 0, self::PAGE);
            $last = count($rows) > self::PAGE ? array_last($page) : null;

            return [
                'jobs' => array_map(static fn(array $row): array => [
                    'id' => (int) $row['id'],
                    'connection' => $row['connection'],
                    'queue' => $row['queue'],
                    'jobClass' => $row['job_class'],
                    'jobId' => $row['job_id'],
                    'status' => $row['status'],
                    'attempt' => (int) $row['attempt'],
                    'runtime' => $row['runtime'] === null ? null : (int) $row['runtime'],
                    'waited' => $row['waited'] === null ? null : (int) $row['waited'],
                    'failedId' => $row['failed_id'],
                    'exceptionClass' => $row['exception_class'],
                    'message' => $row['message'],
                    'worker' => $row['worker'],
                    'finishedAt' => (int) $row['finished_at'],
                ], $page),
                'next' => $last === null ? null : (string) $last['id'],
            ];
        });
    }

    /**
     * Get one page of the failed jobs of a connection
     *
     * @param Request $request
     * @param QueueManager $queue
     * @param Monitor $monitor
     * @return JsonResponse
     */
    public function failed(Request $request, QueueManager $queue, Monitor $monitor): JsonResponse
    {
        return $this->answer(function () use ($request, $queue, $monitor): array {
            $connection = $this->connection($request, $monitor);

            try {
                $rows = $queue->failedPage(self::PAGE + 1, $this->text($request, 'after'), $this->text($request, 'queue'), $connection);
            } catch (\InvalidArgumentException $e) {
                throw HttpException::fromStatusCode(422, $e->getMessage());
            }

            $page = array_slice($rows, 0, self::PAGE);
            $last = count($rows) > self::PAGE ? array_last($page) : null;

            return [
                'connection' => $connection,
                'total' => $queue->connection($connection)->countFailed(),
                'jobs' => array_map(fn(FailedJobRecord $job): array => [
                    ...$this->describe($job),
                    'message' => mb_substr(mb_scrub(strtok($job->exception, "\n") ?: '', 'UTF-8'), 0, 300),
                ], $page),
                'next' => $last?->cursor(),
            ];
        });
    }

    /**
     * Get one failed job with its whole exception
     *
     * @param Request $request
     * @param QueueManager $queue
     * @param Monitor $monitor
     * @return JsonResponse
     */
    public function failedJob(Request $request, QueueManager $queue, Monitor $monitor): JsonResponse
    {
        return $this->answer(function () use ($request, $queue, $monitor): array {
            $connection = $this->connection($request, $monitor);
            $job = $queue->connection($connection)->findFailed($this->failedId($request));

            if ($job === null) {
                throw HttpException::fromStatusCode(404, 'This failed job no longer exists.');
            }

            return [
                ...$this->describe($job),
                'connection' => $connection,
                'exception' => mb_scrub($job->exception, 'UTF-8'),
            ];
        });
    }

    /**
     * Get the open alerts and those solved recently
     *
     * @param Store $store
     * @return JsonResponse
     */
    public function alerts(Store $store): JsonResponse
    {
        $describe = static fn(array $row): array => [
            'id' => (int) $row['id'],
            'rule' => $row['rule'],
            'connection' => $row['connection'],
            'queue' => $row['queue'],
            'message' => $row['message'],
            'openedAt' => (int) $row['opened_at'],
            'resolvedAt' => $row['resolved_at'] === null ? null : (int) $row['resolved_at'],
        ];

        return $this->answer(fn(): array => [
            'open' => array_map($describe, $store->openAlerts()),
            'resolved' => array_map($describe, $store->resolvedAlerts()),
        ]);
    }

    /**
     * Describe a failed job without its payload, which may hold private data
     *
     * @param FailedJobRecord $job
     * @return array<string, mixed>
     */
    private function describe(FailedJobRecord $job): array
    {
        $summary = $job->summary();

        return [
            'id' => (string) $job->id,
            'queue' => $job->queue,
            'jobClass' => $summary->jobClass ?? 'Unknown',
            'jobId' => $summary->jobId,
            'tries' => $summary->tries,
            'failedAt' => $job->failedAt,
        ];
    }
}
