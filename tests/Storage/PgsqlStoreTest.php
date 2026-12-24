<?php

namespace Doppar\Cynosure\Tests\Storage;

use PDO;

class PgsqlStoreTest extends StoreTest
{
    protected function connect(): PDO
    {
        $dsn = getenv('CYNOSURE_TEST_PGSQL_DSN') ?: $this->markTestSkipped('Set CYNOSURE_TEST_PGSQL_DSN to run this test.');

        return new PDO($dsn, getenv('CYNOSURE_TEST_PGSQL_USER') ?: 'postgres', getenv('CYNOSURE_TEST_PGSQL_PASSWORD') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }
}
