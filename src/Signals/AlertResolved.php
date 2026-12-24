<?php

namespace Doppar\Cynosure\Signals;

use Doppar\Cynosure\Alerts\Problem;

final readonly class AlertResolved
{
    /**
     * @param Problem $problem
     */
    public function __construct(public Problem $problem) {}
}
