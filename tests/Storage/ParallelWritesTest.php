<?php

namespace Doppar\Cynosure\Tests\Storage;

use Doppar\Cynosure\Storage\Store;
use Doppar\Cynosure\Tests\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

class ParallelWritesTest extends TestCase
{
    /**
     * @param string $name
     * @param string $user
     */
    #[DataProvider('databases')]
    public function testWorkersThatSaveTogetherLoseNothing(string $name, string $user): void
    {
        $dsn = getenv("CYNOSURE_TEST_{$name}_DSN") ?: $this->markTestSkipped("Set CYNOSURE_TEST_{$name}_DSN to run this test.");
        $user = getenv("CYNOSURE_TEST_{$name}_USER") ?: $user;
        $password = getenv("CYNOSURE_TEST_{$name}_PASSWORD") ?: '';

        $this->pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->useDatabase($this->pdo);
        $this->migrate();
        $processes = [];

        for ($i = 0; $i < 6; $i++) {
            $command = [PHP_BINARY, dirname(__DIR__) . '/Support/record_worker.php', $dsn, $user, $password];
            $processes[] = [proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes];
        }

        $answers = [];

        foreach ($processes as [$process, $pipes]) {
            $answers[] = stream_get_contents($pipes[1]);
            $this->assertSame('', stream_get_contents($pipes[2]));
            $this->assertSame(0, proc_close($process));
        }

        $rows = $this->store()->totals(Store::HOUR, 0, ['job_class']);
        $this->assertSame(array_fill(0, 6, 240), array_column($rows, 'processed'));
        $this->assertCount(1, array_keys($answers, 'opened', true));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function databases(): array
    {
        return ['MySQL' => ['MYSQL', 'root'], 'PostgreSQL' => ['PGSQL', 'postgres']];
    }
}
