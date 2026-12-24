<?php

namespace Doppar\Cynosure\Support;

use Closure;
use Psr\SimpleCache\CacheInterface;

class ShortCache
{
    /**
     * @param CacheInterface $cache
     * @param int $minimum
     * @param int $maximum
     */
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly int $minimum = 2,
        private readonly int $maximum = 60,
    ) {}

    /**
     * Get a value from the cache or compute it
     *
     * @param string $key
     * @param Closure(): array<string, mixed> $compute
     * @return array<string, mixed>
     */
    public function remember(string $key, Closure $compute): array
    {
        $key = 'cynosure_' . md5($key);

        try {
            $version = $this->cache->get("{$key}_version");
            $cached = $this->cache->get($key);

            if (is_array($cached) && $cached['version'] === $version) {
                return $cached['value'];
            }
        } catch (\Throwable) {
            return $compute();
        }

        $started = microtime(true);
        $value = $compute();
        $seconds = (int) ceil((microtime(true) - $started) * 20);

        try {
            $this->cache->set($key, ['version' => $version, 'value' => $value], min($this->maximum, max($this->minimum, $seconds)));
        } catch (\Throwable) {
            return $value;
        }

        return $value;
    }

    /**
     * Forget a value, after an action changed it
     *
     * @param string $key
     * @return void
     */
    public function forget(string $key): void
    {
        try {
            $this->cache->set('cynosure_' . md5($key) . '_version', bin2hex(random_bytes(8)), $this->maximum * 5);
        } catch (\Throwable) {
            return;
        }
    }
}
