<?php

namespace Doppar\Cynosure\Tests\Unit;

use Doppar\Cynosure\Alerts\Problem;
use Doppar\Cynosure\Alerts\Webhook;
use Doppar\Cynosure\Signals\AlertRaised;
use Doppar\Cynosure\Signals\AlertResolved;
use Doppar\Cynosure\Tests\TestCase;

class WebhookTest extends TestCase
{
    private function problem(): Problem
    {
        return new Problem(Problem::WAIT_TIME, 'database', 'emails', 'Slow <b>');
    }

    public function testEveryReceiverGetsItsOwnForm(): void
    {
        $webhook = new Webhook();
        $signal = new AlertRaised($this->problem());

        $this->assertSame(['text'], array_keys($webhook->payload('https://hooks.slack.com/x', 'Title', $signal)));
        $this->assertStringContainsString('Slow &lt;b&gt;', (string) $webhook->payload('https://hooks.slack.com/x', 'Title', $signal)['text']);
        $this->assertSame(['content'], array_keys($webhook->payload('https://discord.com/api/webhooks/x', 'Title', $signal)));

        $other = $webhook->payload('https://example.com', 'Title', new AlertResolved($this->problem()), 'https://shop.test/cynosure');
        $this->assertTrue($other['resolved']);
        $this->assertSame(['emails', 'wait_time'], [$other['queue'], $other['rule']]);
        $this->assertStringEndsWith('https://shop.test/cynosure', (string) $other['text']);
    }

    public function testAnAlertIsPostedAndARefusalIsNoticed(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $log = (string) tempnam(sys_get_temp_dir(), 'cynosure');
        $server = proc_open(
            [PHP_BINARY, '-S', $address, dirname(__DIR__) . '/Support/webhook_receiver.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['CYNOSURE_WEBHOOK_LOG' => $log]
        );

        try {
            for ($i = 0; $i < 100 && !@fsockopen(...explode(':', $address)); $i++) {
                usleep(20000);
            }

            (new Webhook())->send("http://{$address}/ok", 'Title', new AlertRaised($this->problem()));
            $this->assertSame('Slow <b>', json_decode((string) file_get_contents($log), true)['message']);

            $this->expectExceptionMessage('500');
            (new Webhook())->send("http://{$address}/broken", 'Title', new AlertRaised($this->problem()));
        } finally {
            proc_terminate($server);
            proc_close($server);
            unlink($log);
        }
    }

    public function testOnlyWebAddressesAreAllowed(): void
    {
        $this->expectException(\RuntimeException::class);
        (new Webhook())->send('file:///etc/passwd', 'Title', new AlertRaised($this->problem()));
    }
}
