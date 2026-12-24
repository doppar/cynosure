<?php

namespace Doppar\Cynosure\Tests\Support;

use Doppar\Queue\Job;

class FlakyJob extends Job
{
    public $tries = 1;

    public $retryAfter = 0;

    public static bool $fails = true;

    public function __construct(public string $secret = 'private data') {}

    public function handle(): void
    {
        if (self::$fails) {
            throw new \DomainException('The <b>card</b> was declined');
        }
    }
}
