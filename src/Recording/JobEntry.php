<?php

namespace Doppar\Cynosure\Recording;

final readonly class JobEntry
{
    public const PROCESSED = 'processed';
    public const RELEASED = 'released';
    public const FAILED = 'failed';
    public const LOST = 'lost';

    public const STATUSES = [self::PROCESSED, self::RELEASED, self::FAILED, self::LOST];

    /**
     * @param string $connection
     * @param string $queue
     * @param string $jobClass
     * @param string|null $jobId
     * @param string $status
     * @param int $attempt
     * @param int|null $runtime
     * @param int|null $waited
     * @param string|null $failedId
     * @param string|null $exceptionClass
     * @param string|null $message
     * @param string $worker
     * @param int $finishedAt
     */
    public function __construct(
        public string $connection,
        public string $queue,
        public string $jobClass,
        public ?string $jobId,
        public string $status,
        public int $attempt,
        public ?int $runtime,
        public ?int $waited,
        public ?string $failedId,
        public ?string $exceptionClass,
        public ?string $message,
        public string $worker,
        public int $finishedAt,
    ) {}
}
