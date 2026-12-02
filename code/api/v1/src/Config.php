<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi;

use RuntimeException;

/**
 * Immutable module configuration: defaults from config.php merged with the
 * optional, untracked config.local.php.
 */
final class Config
{
    /** @param array<string, mixed> $values */
    private function __construct(private readonly array $values)
    {
    }

    public static function load(string $moduleDir): self
    {
        $defaults = require $moduleDir . '/config.php';
        if (!is_array($defaults)) {
            throw new RuntimeException('Management API config.php must return an array');
        }

        $localPath = $moduleDir . '/config.local.php';
        $local = [];
        if (is_file($localPath)) {
            $local = require $localPath;
            if (!is_array($local)) {
                throw new RuntimeException('Management API config.local.php must return an array');
            }
        }

        return new self(self::merge($defaults, array_intersect_key($local, $defaults)));
    }

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values): self
    {
        return new self($values);
    }

    public function bool(string $key): bool
    {
        return (bool)$this->get($key);
    }

    public function int(string $key): int
    {
        return (int)$this->get($key);
    }

    /** @return list<string> */
    public function stringList(string $key): array
    {
        $value = $this->get($key);
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_filter(
            array_map(static fn(mixed $item): string => is_scalar($item) ? trim((string)$item) : '', $value),
            static fn(string $item): bool => $item !== ''
        ));
    }

    /** Reads a value by dot path, e.g. "rateLimit.requestsPerMinute". */
    public function get(string $key): mixed
    {
        $value = $this->values;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                throw new RuntimeException("Unknown Management API config key: {$key}");
            }
            $value = $value[$segment];
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function merge(array $defaults, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            $isMap = is_array($value) && !array_is_list($value)
                && is_array($defaults[$key] ?? null) && !array_is_list($defaults[$key]);
            $defaults[$key] = $isMap
                ? self::merge($defaults[$key], array_intersect_key($value, $defaults[$key]))
                : $value;
        }
        return $defaults;
    }
}
