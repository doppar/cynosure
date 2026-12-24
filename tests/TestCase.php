<?php

namespace Doppar\Cynosure\Tests;

use Doppar\Cynosure\Storage\Store;
use Doppar\Cynosure\Tests\Support\FlakyJob;
use Doppar\Cynosure\Tests\Support\TestContainer;
use Doppar\Queue\QueueManager;
use Doppar\Queue\QueueWorker;
use PDO;
use Phaseolies\Config\Config;
use Phaseolies\Database\Database;
use Phaseolies\DI\Container;
use Phaseolies\Http\Exceptions\HttpException;
use Phaseolies\Http\Request;
use Phaseolies\Signals\SignalBus;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected int $now = 1_800_000_000;

    protected TestContainer $container;

    protected SignalBus $bus;

    protected PDO $pdo;

    /**
     * @var array<int, object>
     */
    protected array $signals = [];

    /**
     * @var array<string, mixed>
     */
    protected array $config = [];

    protected function setUp(): void
    {
        FlakyJob::$fails = true;

        $this->bus = new SignalBus();
        $this->container = new TestContainer();
        Container::setInstance($this->container);

        $this->container->singleton('config', fn() => new class(fn(): array => $this->config) {
            public function __construct(private readonly \Closure $items) {}

            public function get(?string $key = null, mixed $default = null): mixed
            {
                $value = ($this->items)();

                foreach (explode('.', (string) $key) as $segment) {
                    if (!is_array($value) || !array_key_exists($segment, $value)) {
                        return $default;
                    }

                    $value = $value[$segment];
                }

                return $value;
            }
        });
        $this->container->singleton('abort', static fn() => new class {
            public function abort(int $code, string $message = ''): never
            {
                throw HttpException::fromStatusCode($code, $message);
            }
        });
        $this->container->singleton('signal', fn() => $this->bus);
        $this->container->singleton('log', static fn() => new class {
            public function __call(string $name, array $arguments): void {}
        });

        $this->pdo = $this->connect();
        $this->useDatabase($this->pdo);
        $this->migrate();
    }

    protected function tearDown(): void
    {
        $this->useDatabase(null);
        Container::forgetInstance();
    }

    protected function connect(): PDO
    {
        return new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    protected function useDatabase(?PDO $pdo): void
    {
        $this->configure('database', ['default' => 'default', 'connections' => ['default' => ['driver' => 'sqlite']]]);
        (new \ReflectionProperty(Database::class, 'connections'))->setValue(null, $pdo === null ? [] : ['default' => $pdo]);
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function configure(string $file, array $values): void
    {
        Config::initialize();
        $this->config[$file] = $values;
        (new \ReflectionProperty(Config::class, 'config'))->setValue(null, $this->config);
    }

    protected function migrate(): void
    {
        $this->container->singleton('schema', static fn() => new \Phaseolies\Database\Migration\Schema());
        $this->container->singleton('db', static fn() => new Database('default'));

        $paths = [
            dirname((string) (new \ReflectionClass(QueueManager::class))->getFileName()) . '/database/migrations',
            dirname(__DIR__) . '/database/migrations',
        ];

        foreach ($paths as $path) {
            $migrations = array_map(static fn(string $file): object => require $file, glob($path . '/*.php') ?: []);

            foreach (array_reverse($migrations) as $migration) {
                $migration->down();
            }

            foreach ($migrations as $migration) {
                $migration->up();
            }
        }
    }

    protected function store(): Store
    {
        return new Store('default');
    }

    /**
     * @return \Closure(): int
     */
    protected function clock(): \Closure
    {
        return fn(): int => $this->now;
    }

    protected function queue(): QueueManager
    {
        return new QueueManager([
            'default' => 'database',
            'connections' => ['database' => ['driver' => 'database', 'connection' => 'default', 'lease' => 60]],
        ], $this->clock());
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function request(array $input = []): Request
    {
        return new class($input) extends Request {
            /**
             * @param array<string, mixed> $values
             */
            public function __construct(private readonly array $values) {}

            public function input(?string $key = null, mixed $default = null): mixed
            {
                return $this->values[$key] ?? $default;
            }
        };
    }

    protected function listen(string ...$classes): void
    {
        foreach ($classes as $class) {
            $this->bus->on($class, function (object $signal): void {
                $this->signals[] = $signal;
            });
        }
    }

    protected function runQuietly(QueueWorker $worker, string $queue = 'default'): void
    {
        ob_start();

        try {
            $worker->runNextJob($queue);
        } finally {
            ob_end_clean();
        }
    }
}
