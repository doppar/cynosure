<?php

namespace Doppar\Cynosure\Alerts;

use Doppar\Cynosure\Signals\AlertRaised;
use Doppar\Cynosure\Signals\AlertResolved;

class Webhook
{
    private const TIMEOUT = 5;

    /**
     * Send an alert, and throw an exception when the other side refuses it
     *
     * @param string $url
     * @param string $title
     * @param AlertRaised|AlertResolved $signal
     * @param string|null $dashboard
     * @return void
     */
    public function send(string $url, string $title, AlertRaised|AlertResolved $signal, ?string $dashboard = null): void
    {
        if (!in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new \RuntimeException('The address of the webhook is not valid.');
        }

        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => ['Content-Type: application/json', 'User-Agent: Cynosure'],
            'content' => json_encode($this->payload($url, $title, $signal, $dashboard), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'timeout' => self::TIMEOUT,
            'follow_location' => 0,
            'ignore_errors' => true,
        ]]);

        $answer = @file_get_contents($url, false, $context);
        $status = http_get_last_response_headers()[0] ?? '';

        if ($answer === false || preg_match('#^HTTP/\S+ 2\d\d#', $status) !== 1) {
            throw new \RuntimeException($answer === false ? 'The webhook cannot be reached.' : "The webhook answered with [{$status}].");
        }
    }

    /**
     * Build the message in the form the receiver understands
     *
     * @param string $url
     * @param string $title
     * @param AlertRaised|AlertResolved $signal
     * @param string|null $dashboard
     * @return array<string, bool|string|null>
     */
    public function payload(string $url, string $title, AlertRaised|AlertResolved $signal, ?string $dashboard = null): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $site = (string) config('app.name', 'Doppar');
        $problem = $signal->problem;
        $text = implode("\n", array_filter(["[{$site}] {$title}", $problem->message, $dashboard]));

        return match (true) {
            str_ends_with($host, 'slack.com') => ['text' => strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;'])],
            str_ends_with($host, 'discord.com'), str_ends_with($host, 'discordapp.com') => ['content' => mb_substr($text, 0, 2000)],
            default => [
                'text' => $text,
                'title' => $title,
                'message' => $problem->message,
                'rule' => $problem->rule,
                'connection' => $problem->connection,
                'queue' => $problem->queue,
                'resolved' => $signal instanceof AlertResolved,
                'dashboard' => $dashboard,
            ],
        };
    }
}
