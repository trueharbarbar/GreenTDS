<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Support;

use GreenTds\ManagementApi\Http\ApiException;

/**
 * Strict readers for request parameters. Every reader either returns a value
 * of the promised type or throws a 422 naming the offending field.
 */
final class Input
{
    /** @param array<string, mixed> $data */
    public static function string(array $data, string $key, int $maxLength = 255, bool $required = false, ?string $default = null): ?string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            if ($required) {
                throw self::invalid($key, 'is required');
            }
            return $default;
        }
        $value = $data[$key];
        if (!is_string($value)) {
            throw self::invalid($key, 'must be a string');
        }
        if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw self::invalid($key, 'contains invalid characters');
        }
        if (mb_strlen($value) > $maxLength) {
            throw self::invalid($key, "must be at most {$maxLength} characters");
        }
        if ($required && trim($value) === '') {
            throw self::invalid($key, 'must not be empty');
        }
        return $value;
    }

    /** @param array<string, mixed> $data */
    public static function int(array $data, string $key, int $min, int $max, ?int $default = null, bool $required = false): ?int
    {
        if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            if ($required) {
                throw self::invalid($key, 'is required');
            }
            return $default;
        }
        $value = $data[$key];
        if (is_string($value) && preg_match('/^-?\d{1,18}$/', $value) === 1) {
            $value = (int)$value;
        }
        if (!is_int($value)) {
            throw self::invalid($key, 'must be an integer');
        }
        if ($value < $min || $value > $max) {
            throw self::invalid($key, "must be between {$min} and {$max}");
        }
        return $value;
    }

    /** @param array<string, mixed> $data */
    public static function bool(array $data, string $key, bool $default = false): bool
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return $default;
        }
        $value = $data[$key];
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value) && in_array(strtolower($value), ['true', '1', 'false', '0'], true)) {
            return in_array(strtolower($value), ['true', '1'], true);
        }
        throw self::invalid($key, 'must be a boolean');
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $allowed
     */
    public static function enum(array $data, string $key, array $allowed, ?string $default = null): ?string
    {
        $value = self::string($data, $key, 64, false, $default);
        if ($value !== null && !in_array($value, $allowed, true)) {
            throw self::invalid($key, 'must be one of: ' . implode(', ', $allowed));
        }
        return $value;
    }

    /**
     * Reads a list of strings given either as a JSON array or a comma-separated string.
     *
     * @param array<string, mixed> $data
     * @return list<string>
     */
    public static function stringList(array $data, string $key, int $maxItems = 100, int $maxLength = 255): array
    {
        if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            return [];
        }
        $value = $data[$key];
        if (is_string($value)) {
            $value = array_map('trim', explode(',', $value));
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw self::invalid($key, 'must be a list');
        }
        if (count($value) > $maxItems) {
            throw self::invalid($key, "must contain at most {$maxItems} items");
        }
        $result = [];
        foreach ($value as $item) {
            if (is_int($item)) {
                $item = (string)$item;
            }
            if (!is_string($item) || $item === '' || mb_strlen($item) > $maxLength || preg_match('/[\x00-\x1F\x7F]/', $item) === 1) {
                throw self::invalid($key, 'contains an invalid item');
            }
            $result[] = $item;
        }
        return $result;
    }

    /**
     * Reads a JSON object passed either as a decoded body member or as a JSON string in the query.
     *
     * @param array<string, mixed> $data
     * @return array<string|int, mixed>|null
     */
    public static function structure(array $data, string $key): ?array
    {
        if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            return null;
        }
        $value = $data[$key];
        if (is_string($value)) {
            $value = json_decode($value, true, 16);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw self::invalid($key, 'must be valid JSON');
            }
        }
        if (!is_array($value)) {
            throw self::invalid($key, 'must be an object or a list');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $allowed
     */
    public static function rejectUnknown(array $data, array $allowed): void
    {
        $unknown = array_values(array_diff(array_map('strval', array_keys($data)), $allowed));
        if ($unknown !== []) {
            throw ApiException::validation('Unknown fields: ' . implode(', ', $unknown) . '.', ['unknownFields' => $unknown]);
        }
    }

    public static function invalid(string $field, string $problem): ApiException
    {
        return ApiException::validation("Field '{$field}' {$problem}.", ['field' => $field]);
    }
}
