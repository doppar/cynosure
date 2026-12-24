<?php

namespace Doppar\Cynosure\Support;

final readonly class Settings
{
    /**
     * @param array<string, mixed> $values
     */
    public function __construct(private array $values) {}

    /**
     * Create the settings from the application's config
     *
     * @return self
     */
    public static function fromConfig(): self
    {
        $defaults = require dirname(__DIR__, 2) . '/config/cynosure.php';

        return new self(self::merge($defaults, (array) config('cynosure', [])));
    }

    /**
     * Determine if Cynosure is turned on
     *
     * @return bool
     */
    public function enabled(): bool
    {
        return (bool) $this->get('enabled', true);
    }

    /**
     * Get the path of the dashboard, without slashes around it
     *
     * @return string
     */
    public function path(): string
    {
        return trim((string) $this->get('path', 'cynosure'), '/') ?: 'cynosure';
    }

    /**
     * Get a value by its dotted key
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->values;

        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * Get the alert rules of a queue
     *
     * @param string $queue
     * @return array<string, mixed>
     */
    public function rulesFor(string $queue): array
    {
        $queues = (array) $this->get('alerts.queues', []);

        return array_merge((array) $this->get('alerts.rules', []), (array) ($queues[$queue] ?? []));
    }

    /**
     * Fill missing settings with their defaults, at every level
     *
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function merge(array $defaults, array $values): array
    {
        foreach ($values as $key => $value) {
            $nested = is_array($value) && is_array($defaults[$key] ?? null) && !array_is_list($defaults[$key]);
            $defaults[$key] = $nested ? self::merge($defaults[$key], $value) : $value;
        }

        return $defaults;
    }
}
