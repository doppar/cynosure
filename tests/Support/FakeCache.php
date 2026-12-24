<?php

namespace Doppar\Cynosure\Tests\Support;

use Psr\SimpleCache\CacheInterface;

class FakeCache implements CacheInterface
{
    /**
     * @var array<string, mixed>
     */
    public array $items = [];

    /**
     * @var array<string, mixed>
     */
    public array $ttl = [];

    public bool $isBroken = false;

    public function get(string $key, mixed $default = null): mixed
    {
        if ($this->isBroken) {
            throw new \RuntimeException('The cache is down');
        }

        return $this->items[$key] ?? $default;
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        $this->items[$key] = $value;
        $this->ttl[$key] = $ttl;

        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->items[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->items = [];

        return true;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        return [];
    }

    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
    {
        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        return true;
    }

    public function has(string $key): bool
    {
        return isset($this->items[$key]);
    }
}
