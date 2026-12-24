<?php

namespace Doppar\Cynosure\Recording;

use Closure;
use Doppar\Cynosure\Storage\Store;
use Doppar\Queue\Signals\JobFailed;
use Doppar\Queue\Signals\JobLeaseLost;
use Doppar\Queue\Signals\JobProcessed;
use Doppar\Queue\Signals\JobReleased;
use Doppar\Queue\Signals\JobSignal;
use Doppar\Queue\Signals\JobStarted;

class Recorder
{
    /**
     * Seconds between two writes
     *
     * @var int
     */
    public const FLUSH_EVERY = 5;

    /**
     * Seconds to wait before writing again after an error
     *
     * @var int
     */
    public const RETRY_AFTER = 30;

    /**
     * Most entries and tallies kept in memory while the database is unavailable
     *
     * @var int
     */
    public const BUFFER_LIMIT = 1000;

    /**
     * @var array<string, Tally>
     */
    private array $tallies = [];

    /**
     * @var array<int, JobEntry>
     */
    private array $entries = [];

    private int $flushAt = 0;

    private int $sampleMinute = 0;

    private int $sampled = 0;

    private ?string $startedJob = null;

    private ?int $waited = null;

    private bool $failing = false;

    private readonly string $worker;

    /**
     * The process that owns the buffer. Jobs with a timeout run in a copy of it.
     *
     * @var int
     */
    private readonly int $process;

    /**
     * @param Store $store
     * @param int $perMinute
     * @param Closure(): int $clock
     * @param Closure(string): void $report
     */
    public function __construct(
        private readonly Store $store,
        private readonly int $perMinute,
        private readonly Closure $clock,
        private readonly Closure $report,
    ) {
        $this->process = (int) getmypid();
        $this->worker = gethostname() . ':' . $this->process;
    }

    /**
     * Remember how long the job waited
     *
     * @param JobStarted $signal
     * @return void
     */
    public function started(JobStarted $signal): void
    {
        $this->startedJob = $signal->jobId;
        $this->waited = $signal->waited;

        if ($signal->waited !== null) {
            $this->tally($signal)->addWait($signal->waited);
        }
    }

    /**
     * Record a job that finished
     *
     * @param JobProcessed $signal
     * @return void
     */
    public function processed(JobProcessed $signal): void
    {
        $runtime = (int) round($signal->runtime);
        $tally = $this->tally($signal);
        $tally->processed++;
        $tally->addRuntime($runtime);

        if ($this->takeSample()) {
            $this->remember($signal, JobEntry::PROCESSED, $signal->attempt, $signal->runtime);
        }

        $this->flushWhenDue();
    }

    /**
     * Record an attempt that failed and will be retried
     *
     * @param JobReleased $signal
     * @return void
     */
    public function released(JobReleased $signal): void
    {
        $this->tally($signal)->released++;

        if ($this->takeSample()) {
            $this->remember($signal, JobEntry::RELEASED, $signal->attempt, $signal->runtime, null, $signal->exceptionClass, $signal->exception);
        }

        $this->flushWhenDue();
    }

    /**
     * Record a job that used up its attempts
     *
     * @param JobFailed $signal
     * @return void
     */
    public function failed(JobFailed $signal): void
    {
        $this->tally($signal)->failed++;

        $this->remember(
            $signal,
            JobEntry::FAILED,
            $signal->attempt,
            $signal->runtime,
            $signal->failedId === null ? null : (string) $signal->failedId,
            $signal->exceptionClass,
            $signal->exception
        );

        $this->flushWhenDue();
    }

    /**
     * Record an attempt that ended after another worker could take over the job
     *
     * @param JobLeaseLost $signal
     * @return void
     */
    public function lost(JobLeaseLost $signal): void
    {
        $this->tally($signal)->lost++;
        $this->remember($signal, JobEntry::LOST, $signal->attempt, $signal->runtime);
        $this->flushWhenDue();
    }

    /**
     * Save the buffer if the last write is long enough ago
     *
     * @return void
     */
    public function flushWhenDue(): void
    {
        if (($this->clock)() >= $this->flushAt) {
            $this->flush();
        }
    }

    /**
     * Save the buffer now, and keep it for the next try when that fails
     *
     * @return bool
     */
    public function flush(): bool
    {
        if ((int) getmypid() !== $this->process) {
            return false;
        }

        $this->flushAt = ($this->clock)() + self::FLUSH_EVERY;

        if ($this->tallies === [] && $this->entries === []) {
            return true;
        }

        try {
            $this->store->record(array_values($this->tallies), $this->entries);
        } catch (\Throwable $e) {
            $this->flushAt = ($this->clock)() + self::RETRY_AFTER;
            $this->tallies = array_slice($this->tallies, -self::BUFFER_LIMIT, null, true);

            if (!$this->failing) {
                $this->failing = true;
                ($this->report)('Cynosure could not save its records: ' . $e->getMessage());
            }

            return false;
        }

        $this->failing = false;
        $this->tallies = [];
        $this->entries = [];

        return true;
    }

    /**
     * Get the counters of a job class for the current minute
     *
     * @param JobSignal $signal
     * @return Tally
     */
    private function tally(JobSignal $signal): Tally
    {
        $now = ($this->clock)();
        $minute = $now - $now % 60;
        $class = $this->className($signal->jobClass);
        $key = implode("\0", [$minute, $signal->connection, $signal->queue, $class]);

        return $this->tallies[$key] ??= new Tally($signal->connection, $signal->queue, $class, $minute);
    }

    /**
     * Determine if one more finished job may be kept this minute
     *
     * @return bool
     */
    private function takeSample(): bool
    {
        $minute = intdiv(($this->clock)(), 60);

        if ($minute !== $this->sampleMinute) {
            $this->sampleMinute = $minute;
            $this->sampled = 0;
        }

        return ++$this->sampled <= $this->perMinute;
    }

    /**
     * Add a job to the history
     *
     * @param JobSignal $signal
     * @param string $status
     * @param int $attempt
     * @param float|null $runtime
     * @param string|null $failedId
     * @param string|null $exceptionClass
     * @param \Throwable|null $exception
     * @return void
     */
    private function remember(
        JobSignal $signal,
        string $status,
        int $attempt,
        ?float $runtime,
        ?string $failedId = null,
        ?string $exceptionClass = null,
        ?\Throwable $exception = null
    ): void {
        if (count($this->entries) >= self::BUFFER_LIMIT) {
            array_shift($this->entries);
        }

        $this->entries[] = new JobEntry(
            $signal->connection,
            $signal->queue,
            $this->className($signal->jobClass),
            $signal->jobId,
            $status,
            $attempt,
            $runtime === null ? null : (int) round($runtime),
            $this->startedJob === $signal->jobId ? $this->waited : null,
            $failedId,
            $exceptionClass === null ? null : $this->className($exceptionClass),
            $exception === null ? null : mb_substr(mb_scrub($exception->getMessage(), 'UTF-8'), 0, 1000),
            $this->worker,
            ($this->clock)()
        );
    }

    /**
     * Shorten a class name to what the tables can hold
     *
     * @param string|null $class
     * @return string
     */
    private function className(?string $class): string
    {
        $class = explode("\0", $class ?? 'Unknown')[0];

        return mb_substr($class, -191);
    }
}
