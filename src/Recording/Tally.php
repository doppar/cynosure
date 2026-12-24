<?php

namespace Doppar\Cynosure\Recording;

final class Tally
{
    public int $processed = 0;

    public int $failed = 0;

    public int $released = 0;

    public int $lost = 0;

    public int $runtimeTotal = 0;

    public int $runtimeMax = 0;

    public int $waitTotal = 0;

    public int $waitCount = 0;

    public int $waitMax = 0;

    /**
     * @param string $connection
     * @param string $queue
     * @param string $jobClass
     * @param int $minute
     */
    public function __construct(
        public readonly string $connection,
        public readonly string $queue,
        public readonly string $jobClass,
        public readonly int $minute,
    ) {}

    /**
     * Add the time a finished job took, in milliseconds
     *
     * @param int $runtime
     * @return void
     */
    public function addRuntime(int $runtime): void
    {
        $this->runtimeTotal += $runtime;
        $this->runtimeMax = max($this->runtimeMax, $runtime);
    }

    /**
     * Add the time a job waited before it started, in seconds
     *
     * @param int $seconds
     * @return void
     */
    public function addWait(int $seconds): void
    {
        $this->waitTotal += $seconds;
        $this->waitCount++;
        $this->waitMax = max($this->waitMax, $seconds);
    }
}
