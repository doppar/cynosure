<?php

namespace Doppar\Cynosure\Signals;

use Doppar\Cynosure\Alerts\Problem;

final readonly class AlertRaised
{
    /**
     * @param Problem $problem
     * @param bool $reminder
     */
    public function __construct(
        public Problem $problem,
        public bool $reminder = false,
    ) {}
}
