<?php

namespace Doppar\Cynosure\Alerts;

use Closure;
use Doppar\Cynosure\Signals\AlertRaised;
use Doppar\Cynosure\Signals\AlertResolved;
use Doppar\Cynosure\Support\Settings;
use Phaseolies\Signals\Contracts\SignalBusInterface;
use Phaseolies\Support\Mail\Mailable;

class Announcer
{
    /**
     * @param Settings $settings
     * @param SignalBusInterface $signals
     * @param Closure(string, Mailable): void $mail
     * @param Closure(string, string, AlertRaised|AlertResolved, string|null): void $post
     * @param Closure(string): void $report
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly SignalBusInterface $signals,
        private readonly Closure $mail,
        private readonly Closure $post,
        private readonly Closure $report,
    ) {}

    /**
     * Tell the application about an alert
     *
     * @param AlertRaised|AlertResolved $signal
     * @return void
     */
    public function emit(AlertRaised|AlertResolved $signal): void
    {
        $this->signals->settle($signal);
    }

    /**
     * Send an alert to every configured address and webhook
     *
     * @param AlertRaised|AlertResolved $signal
     * @return bool
     */
    public function send(AlertRaised|AlertResolved $signal): bool
    {
        $title = $this->title($signal);
        $results = [];

        foreach ($this->addresses('mail') as $recipient) {
            $results[] = $this->attempt($recipient, fn() => ($this->mail)($recipient, new AlertMail($title, $signal->problem, $this->url())));
        }

        foreach ($this->addresses('webhooks') as $webhook) {
            $name = (string) parse_url($webhook, PHP_URL_HOST);
            $results[] = $this->attempt($name, fn() => ($this->post)($webhook, $title, $signal, $this->url()));
        }

        return $results === [] || in_array(true, $results, true);
    }

    /**
     * Try to send one message
     *
     * @param string $target
     * @param Closure(): mixed $send
     * @return bool
     */
    private function attempt(string $target, Closure $send): bool
    {
        try {
            $send();

            return true;
        } catch (\Throwable $e) {
            ($this->report)("Cynosure could not send an alert to {$target}: " . $e->getMessage());

            return false;
        }
    }

    /**
     * Get the configured addresses of one kind
     *
     * @param string $kind
     * @return array<int, string>
     */
    private function addresses(string $kind): array
    {
        return array_values(array_filter(array_map('trim', (array) $this->settings->get("alerts.{$kind}", []))));
    }

    /**
     * Get the subject of an alert
     *
     * @param AlertRaised|AlertResolved $signal
     * @return string
     */
    private function title(AlertRaised|AlertResolved $signal): string
    {
        $target = $signal->problem->queue ?? $signal->problem->connection;

        $title = match ($signal->problem->rule) {
            Problem::WAIT_TIME => "Queue {$target} is too slow",
            Problem::WAITING_JOBS => "Queue {$target} has too many waiting jobs",
            Problem::FAILED_JOBS => "Jobs of queue {$target} are failing",
            Problem::WITHOUT_WORKER => "Queue {$target} has no worker",
            Problem::STALLED_WORKER => "A worker of queue {$target} is stuck",
            default => "Queue connection {$target} is not available",
        };

        return match (true) {
            $signal instanceof AlertResolved => "Solved: {$title}",
            $signal->reminder => "Reminder: {$title}",
            default => $title,
        };
    }

    /**
     * Get the address of the dashboard
     *
     * @return string|null
     */
    private function url(): ?string
    {
        $base = rtrim((string) config('app.url', ''), '/');

        return $base === '' ? null : "{$base}/{$this->settings->path()}/alerts";
    }
}
