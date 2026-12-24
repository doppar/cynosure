<?php

namespace Doppar\Cynosure\Tests\Storage;

use PDO;

class MysqlStoreTest extends StoreTest
{
    protected function connect(): PDO
    {
        $dsn = getenv('CYNOSURE_TEST_MYSQL_DSN') ?: $this->markTestSkipped('Set CYNOSURE_TEST_MYSQL_DSN to run this test.');

        return new PDO($dsn, getenv('CYNOSURE_TEST_MYSQL_USER') ?: 'root', getenv('CYNOSURE_TEST_MYSQL_PASSWORD') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }
}
