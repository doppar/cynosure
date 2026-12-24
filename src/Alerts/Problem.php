<?php

namespace Doppar\Cynosure\Alerts;

final readonly class Problem
{
    public const WAIT_TIME = 'wait_time';
    public const WAITING_JOBS = 'waiting_jobs';
    public const FAILED_JOBS = 'failed_jobs';
    public const WITHOUT_WORKER = 'without_worker';
    public const STALLED_WORKER = 'stalled_worker';
    public const UNREACHABLE = 'unreachable';

    /**
     * @param string $rule
     * @param string $connection
     * @param string|null $queue
     * @param string $message
     */
    public function __construct(
        public string $rule,
        public string $connection,
        public ?string $queue,
        public string $message,
    ) {}

    /**
     * Identify the same problem across checks
     *
     * @return string
     */
    public function key(): string
    {
        return md5(implode("\0", [$this->rule, $this->connection, $this->queue ?? '']));
    }
}
