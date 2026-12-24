<?php

namespace Doppar\Cynosure\Signals;

final readonly class QueueActionPerformed
{
    /**
     * @param string $action
     * @param string $connection
     * @param string|null $queue
     * @param string|null $failedId
     * @param int $affected
     * @param string|int|null $userId
     */
    public function __construct(
        public string $action,
        public string $connection,
        public ?string $queue,
        public ?string $failedId,
        public int $affected,
        public string|int|null $userId,
    ) {}
}
