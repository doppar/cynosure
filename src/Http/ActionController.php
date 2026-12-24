<?php

namespace Doppar\Cynosure\Http;

use Closure;
use Doppar\Cynosure\Signals\QueueActionPerformed;
use Doppar\Cynosure\Support\Access;
use Doppar\Cynosure\Support\Monitor;
use Doppar\Cynosure\Support\ShortCache;
use Doppar\Queue\QueueManager;
use Doppar\Queue\Support\FailedJobRecord;
use Phaseolies\Http\Exceptions\HttpException;
use Phaseolies\Http\Request;
use Phaseolies\Http\Response\JsonResponse;
use Phaseolies\Signals\Contracts\SignalBusInterface;
use Phaseolies\Support\Facades\Log;

class ActionController extends Controller
{
    /**
     * Failed jobs handled by one request. The dashboard repeats the request for more.
     *
     * @var int
     */
    private const BATCH = 100;

    /**
     * @param Access $access
     * @param QueueManager $queue
     * @param Monitor $monitor
     * @param ShortCache $cache
     * @param SignalBusInterface $signals
     */
    public function __construct(
        Access $access,
        private readonly QueueManager $queue,
        private readonly Monitor $monitor,
        private readonly ShortCache $cache,
        private readonly SignalBusInterface $signals,
    ) {
        parent::__construct($access);
    }

    /**
     * Determine if the current user may use this controller
     *
     * @return bool
     */
    protected function isAllowed(): bool
    {
        return $this->access->canManage();
    }

    /**
     * Stop workers from taking jobs of a queue
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function pause(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request): array {
            $connection = $this->connection($request, $this->monitor);
            $queue = $this->queueName($request);
            $this->queue->pause($queue, $connection);

            return $this->done('pause', $connection, $queue);
        });
    }

    /**
     * Let workers take jobs of a paused queue again
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function resume(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request): array {
            $connection = $this->connection($request, $this->monitor);
            $queue = $this->queueName($request);
            $this->queue->resume($queue, $connection);

            return $this->done('resume', $connection, $queue);
        });
    }

    /**
     * Delete every job that waits in a queue
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function clear(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request): array {
            $connection = $this->connection($request, $this->monitor);
            $queue = $this->queueName($request);

            return $this->done('clear', $connection, $queue, null, $this->queue->clear($queue, $connection));
        });
    }

    /**
     * Ask the workers of a connection to stop after their current job
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function restart(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request): array {
            $connection = $this->connection($request, $this->monitor);
            $this->queue->restartWorkers($connection);

            return $this->done('restart', $connection);
        });
    }

    /**
     * Put one failed job back on its queue
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function retry(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request): array {
            $connection = $this->connection($request, $this->monitor);
            $id = $this->failedId($request);

            try {
                $retried = $this->queue->retryFailed($id, $connection);
            } catch (\Throwable $e) {
                throw HttpException::fromStatusCode(409, 'This job cannot be retried: ' . $e->getMessage(), $e);
            }

            if (!$retried) {
                throw HttpException::fromStatusCode(409, 'This job was retried already, or an identical unique job is waiting.');
            }

            return $this->done('retry', $connection, null, $id);
        });
    }

    /**
     * Delete one failed job
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function forget(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request): array {
            $connection = $this->connection($request, $this->monitor);
            $id = $this->failedId($request);

            if (!$this->queue->connection($connection)->forgetFailed($id)) {
                throw HttpException::fromStatusCode(404, 'This failed job no longer exists.');
            }

            return $this->done('delete', $connection, null, $id);
        });
    }

    /**
     * Retry the next failed jobs of a connection or queue
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function retryMany(Request $request): JsonResponse
    {
        return $this->answer(fn(): array => $this->batch(
            $request,
            'retry',
            fn(FailedJobRecord $job, string $connection): bool => $this->queue->retryFailed($job, $connection)
        ));
    }

    /**
     * Delete the next failed jobs of a connection or queue
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function forgetMany(Request $request): JsonResponse
    {
        return $this->answer(fn(): array => $this->batch(
            $request,
            'delete',
            fn(FailedJobRecord $job, string $connection): bool => $this->queue->connection($connection)->forgetFailed($job->id)
        ));
    }

    /**
     * Handle one batch, leaving out jobs that failed after the first batch started
     *
     * @param Request $request
     * @param string $action
     * @param Closure(FailedJobRecord, string): bool $handle
     * @return array<string, mixed>
     */
    private function batch(Request $request, string $action, Closure $handle): array
    {
        $connection = $this->connection($request, $this->monitor);
        $queue = $this->text($request, 'queue');
        $jobClass = $this->text($request, 'job');
        $until = $this->text($request, 'until');
        $until = $until !== null && ctype_digit($until) ? (int) $until : time();

        try {
            $jobs = $this->queue->failedPage(self::BATCH, $this->text($request, 'after'), $queue, $connection);
        } catch (\InvalidArgumentException $e) {
            throw HttpException::fromStatusCode(422, $e->getMessage(), $e);
        }

        $affected = 0;
        $skipped = 0;

        foreach ($jobs as $job) {
            if ($job->failedAt > $until || ($jobClass !== null && $job->summary()->jobClass !== $jobClass)) {
                continue;
            }

            try {
                $handle($job, $connection) ? $affected++ : $skipped++;
            } catch (\Throwable $e) {
                $skipped++;
                Log::warning("Cynosure could not {$action} the failed job {$job->id}: " . $e->getMessage());
            }
        }

        return [
            ...$this->done($action, $connection, $queue, null, $affected),
            'skipped' => $skipped,
            'until' => $until,
            'next' => count($jobs) === self::BATCH ? $jobs[self::BATCH - 1]->cursor() : null,
        ];
    }

    /**
     * Log an action, announce it and describe it for the dashboard
     *
     * @param string $action
     * @param string $connection
     * @param string|null $queue
     * @param string|null $failedId
     * @param int $affected
     * @return array<string, mixed>
     */
    private function done(string $action, string $connection, ?string $queue = null, ?string $failedId = null, int $affected = 1): array
    {
        $signal = new QueueActionPerformed($action, $connection, $queue, $failedId, $affected, $this->access->userId());

        Log::info("Cynosure: {$action}", get_object_vars($signal));
        $this->signals->settle($signal);
        $this->cache->forget('state');

        return ['affected' => $affected];
    }

    /**
     * Read the queue from the request
     *
     * @param Request $request
     * @return string
     */
    private function queueName(Request $request): string
    {
        return $this->text($request, 'queue') ?? throw HttpException::fromStatusCode(422, 'Choose a queue.');
    }
}
