<?php

namespace Doppar\Cynosure\Tests\Http;

use Doppar\Queue\QueueManager;
use Predis\Client;

class RedisTest extends ControllerTest
{
    protected function queue(): QueueManager
    {
        $url = getenv('CYNOSURE_TEST_REDIS_URL') ?: $this->markTestSkipped('Set CYNOSURE_TEST_REDIS_URL to run this test.');
        $prefix = 'cynosure_test_' . getmypid();
        $client = new Client($url);

        foreach ($client->keys("*{$prefix}*") as $key) {
            $client->del($key);
        }

        return new QueueManager([
            'default' => 'redis',
            'connections' => ['redis' => ['driver' => 'redis', 'connection' => $url, 'prefix' => $prefix, 'lease' => 60]],
        ], $this->clock());
    }

    protected function tearDown(): void
    {
        if (getenv('CYNOSURE_TEST_REDIS_URL')) {
            $this->queue();
        }

        parent::tearDown();
    }
}
