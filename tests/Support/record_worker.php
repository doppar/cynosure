<?php

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Doppar\Cynosure\Recording\Tally;
use Doppar\Cynosure\Storage\Store;
use Phaseolies\Database\Database;

$pdo = new PDO($argv[1], $argv[2], $argv[3], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
(new ReflectionProperty(Database::class, 'connections'))->setValue(null, ['default' => $pdo]);
$store = new Store('default');

for ($round = 0; $round < 40; $round++) {
    $tallies = [];

    foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $class) {
        $tally = new Tally('database', 'default', $class, 7200);
        $tally->processed = 1;
        $tallies[] = $tally;
    }

    shuffle($tallies);
    $store->record($tallies, []);
}

echo $store->openAlert('same', 'wait_time', 'database', null, 'Slow', 1) ? 'opened' : 'known';
