<?php

namespace Doppar\Cynosure\Alerts;

use Phaseolies\Support\Mail\Mailable;

class AlertMail extends Mailable
{
    /**
     * @param string $title
     * @param Problem $problem
     * @param string|null $url
     */
    public function __construct(string $title, Problem $problem, ?string $url = null)
    {
        $site = (string) config('app.name', 'Doppar');
        $this->subject = "[{$site}] {$title}";

        $lines = array_filter([
            $problem->message,
            "Connection: {$problem->connection}",
            $problem->queue === null ? null : "Queue: {$problem->queue}",
            $url === null ? null : "Dashboard: {$url}",
        ]);

        $escape = static fn(string $line): string => htmlspecialchars($line, ENT_QUOTES, 'UTF-8');

        $this->text(implode("\n", $lines));
        $this->html('<h2>' . $escape($title) . '</h2><p>' . implode('<br>', array_map($escape, $lines)) . '</p>');
    }
}
