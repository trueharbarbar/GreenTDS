<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Support;

use GreenTds\ManagementApi\Http\ApiException;

/**
 * Validates report filters before they reach the tracker's query builders.
 *
 * The tracker silently skips rules it does not understand, which for an API
 * client would mean getting unfiltered data without noticing. Here an unknown
 * field or operator is an error instead.
 *
 * Shape: {"condition": "AND"|"OR", "rules": [{"field", "operator", "value"}]}
 */
final class Filters
{
    public const OPERATORS = ['=', '!=', 'in', 'not_in', 'is_null', 'is_not_null'];
    private const MAX_RULES = 50;
    private const MAX_LIST_VALUES = 500;
    private const MAX_VALUE_LENGTH = 512;

    /**
     * @param list<string> $allowedFields plain column names; "param.<key>" is always allowed
     * @return array{}|array{condition: string, rules: list<array{field: string, operator: string, value: mixed}>}
     */
    public static function normalize(mixed $raw, array $allowedFields, string $fieldName = 'filters'): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (!is_array($raw) || array_is_list($raw)) {
            throw Input::invalid($fieldName, 'must be an object with "condition" and "rules"');
        }
        Input::rejectUnknown($raw, ['condition', 'rules']);

        $condition = strtoupper((string)($raw['condition'] ?? 'AND'));
        if (!in_array($condition, ['AND', 'OR'], true)) {
            throw Input::invalid("{$fieldName}.condition", 'must be AND or OR');
        }
        $rules = $raw['rules'] ?? [];
        if (!is_array($rules) || !array_is_list($rules)) {
            throw Input::invalid("{$fieldName}.rules", 'must be a list');
        }
        if (count($rules) > self::MAX_RULES) {
            throw Input::invalid("{$fieldName}.rules", 'must contain at most ' . self::MAX_RULES . ' rules');
        }

        $normalized = [];
        foreach ($rules as $index => $rule) {
            $path = "{$fieldName}.rules[{$index}]";
            if (!is_array($rule) || array_is_list($rule)) {
                throw Input::invalid($path, 'must be an object');
            }
            Input::rejectUnknown($rule, ['field', 'operator', 'value']);

            $field = $rule['field'] ?? null;
            if (!is_string($field) || !self::isAllowedField($field, $allowedFields)) {
                throw ApiException::validation(
                    "Field '{$path}.field' is not filterable here.",
                    ['field' => "{$path}.field", 'allowed' => array_merge($allowedFields, ['param.<name>'])]
                );
            }
            $operator = $rule['operator'] ?? null;
            if (!is_string($operator) || !in_array($operator, self::OPERATORS, true)) {
                throw Input::invalid("{$path}.operator", 'must be one of: ' . implode(', ', self::OPERATORS));
            }

            $normalized[] = [
                'field' => $field,
                'operator' => $operator,
                'value' => self::normalizeValue($operator, $rule['value'] ?? null, "{$path}.value"),
            ];
        }

        return $normalized === [] ? [] : ['condition' => $condition, 'rules' => $normalized];
    }

    /** @param list<string> $allowedFields */
    public static function isAllowedField(string $field, array $allowedFields): bool
    {
        return in_array($field, $allowedFields, true)
            || preg_match('/^param\.[A-Za-z0-9_]{1,64}$/', $field) === 1;
    }

    private static function normalizeValue(string $operator, mixed $value, string $path): mixed
    {
        if ($operator === 'is_null' || $operator === 'is_not_null') {
            return '';
        }
        if ($operator === 'in' || $operator === 'not_in') {
            if (is_string($value)) {
                $value = array_map('trim', explode(',', $value));
            }
            if (!is_array($value) || !array_is_list($value) || $value === []) {
                throw Input::invalid($path, 'must be a non-empty list');
            }
            if (count($value) > self::MAX_LIST_VALUES) {
                throw Input::invalid($path, 'must contain at most ' . self::MAX_LIST_VALUES . ' values');
            }
            return array_map(static fn(mixed $item): string => self::scalar($item, $path), $value);
        }
        return self::scalar($value, $path);
    }

    private static function scalar(mixed $value, string $path): string
    {
        if (is_bool($value) || (!is_string($value) && !is_int($value) && !is_float($value))) {
            throw Input::invalid($path, 'must be a string or a number');
        }
        $value = (string)$value;
        if (strlen($value) > self::MAX_VALUE_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw Input::invalid($path, 'is too long or contains control characters');
        }
        return $value;
    }
}
