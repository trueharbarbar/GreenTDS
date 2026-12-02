<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Docs;

/**
 * Turns the OpenAPI specification into a flat, ready-to-render endpoint
 * reference: one entry per call with its parameters, a runnable curl example
 * and a sample response.
 *
 * Both the admin panel's API page and the Markdown reference in docs/ are
 * produced from this, so they cannot drift apart or away from the specification.
 */
final class Reference
{
    /** Tag in the specification => section of the reference. */
    private const SECTION_OF_TAG = [
        'ping' => 'general', 'auth' => 'general', 'meta' => 'general',
        'campaigns' => 'campaigns',
        'statistics' => 'statistics',
        'clicks' => 'clicks', 'trafficback' => 'clicks',
        'settings' => 'settings',
        'files' => 'files',
        'system' => 'system',
    ];
    private const METHOD_ORDER = ['get' => 0, 'post' => 1, 'put' => 2, 'patch' => 3, 'delete' => 4];
    private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * @param array<string, mixed> $specification decoded openapi.json
     * @param array<string, array{summary?: string, description?: string}> $translations "METHOD /path" => texts
     * @param array<string, string> $parameterTranslations English parameter description => translated one
     * @return array<string, list<array<string, mixed>>> section id => operations, in specification order
     */
    public static function build(
        array $specification,
        string $baseUrl = '$BASE',
        array $translations = [],
        array $parameterTranslations = [],
    ): array {
        $sections = array_fill_keys(array_values(array_unique(self::SECTION_OF_TAG)), []);
        foreach ((array)($specification['paths'] ?? []) as $path => $operations) {
            $methods = array_keys((array)$operations);
            usort($methods, static fn(string $a, string $b): int => (self::METHOD_ORDER[$a] ?? 9) <=> (self::METHOD_ORDER[$b] ?? 9));
            foreach ($methods as $method) {
                $operation = $operations[$method];
                $key = strtoupper($method) . ' ' . $path;
                $section = self::SECTION_OF_TAG[(string)($operation['tags'][0] ?? '')] ?? 'general';
                $sections[$section][] = self::operation(
                    (string)$path,
                    strtoupper($method),
                    (array)$operation,
                    $baseUrl,
                    $translations[$key] ?? [],
                    $parameterTranslations,
                );
            }
        }
        return array_filter($sections, static fn(array $operations): bool => $operations !== []);
    }

    /** A stable anchor for "METHOD /path", safe for HTML ids and Markdown links. */
    public static function anchor(string $method, string $path): string
    {
        return strtolower($method) . '-' . trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($path)), '-');
    }

    public static function json(mixed $value): string
    {
        return (string)json_encode($value, self::JSON_FLAGS);
    }

    /**
     * @param array<string, mixed> $operation
     * @param array{summary?: string, description?: string} $texts
     * @param array<string, string> $parameterTranslations
     * @return array<string, mixed>
     */
    private static function operation(
        string $path,
        string $method,
        array $operation,
        string $baseUrl,
        array $texts,
        array $parameterTranslations,
    ): array {
        $scope = $operation['x-required-scope'] ?? null;
        $description = (string)($texts['description'] ?? $operation['description'] ?? '');
        // The specification repeats the scope inside the description for plain OpenAPI viewers.
        $description = trim((string)preg_replace('/\n*Required scope: `[^`]+`\.\s*$/', '', $description));

        $parameters = [];
        foreach ((array)($operation['parameters'] ?? []) as $parameter) {
            $schema = (array)($parameter['schema'] ?? []);
            $type = (string)($schema['type'] ?? 'string');
            if (isset($schema['enum'])) {
                $type = implode(' | ', array_map('strval', (array)$schema['enum']));
            }
            $parameterDescription = (string)($parameter['description'] ?? '');
            $parameters[] = [
                'name' => (string)$parameter['name'],
                'in' => (string)$parameter['in'],
                'required' => (bool)($parameter['required'] ?? false),
                'type' => $type,
                'default' => $schema['default'] ?? null,
                'description' => $parameterTranslations[$parameterDescription] ?? $parameterDescription,
                'example' => $parameter['example'] ?? null,
            ];
        }

        $requestExample = $operation['requestBody']['content']['application/json']['example'] ?? null;
        $form = isset($operation['requestBody']['content']['multipart/form-data'])
            ? array_values((array)($operation['x-curl-form'] ?? []))
            : [];

        $responseStatus = 204;
        $responseExample = null;
        foreach ((array)($operation['responses'] ?? []) as $status => $response) {
            if (in_array((string)$status, ['200', '201', '204'], true)) {
                $responseStatus = (int)$status;
                $responseExample = $response['content']['application/json']['example'] ?? null;
                break;
            }
        }

        return [
            'anchor' => self::anchor($method, $path),
            'method' => $method,
            'path' => $path,
            'summary' => (string)($texts['summary'] ?? $operation['summary'] ?? ''),
            'description' => $description,
            'scope' => is_string($scope) ? $scope : null,
            'parameters' => $parameters,
            'request' => $requestExample === null ? null : self::json($requestExample),
            'curl' => self::curl($method, $path, $parameters, $requestExample, $form, $baseUrl),
            'responseStatus' => $responseStatus,
            'response' => $responseExample === null ? null : self::json($responseExample),
        ];
    }

    /**
     * @param list<array<string, mixed>> $parameters
     * @param list<string> $form
     */
    private static function curl(string $method, string $path, array $parameters, mixed $body, array $form, string $baseUrl): string
    {
        $url = $path;
        $query = [];
        foreach ($parameters as $parameter) {
            if ($parameter['example'] === null) {
                continue;
            }
            $value = is_bool($parameter['example']) ? ($parameter['example'] ? 'true' : 'false') : (string)$parameter['example'];
            if ($parameter['in'] === 'path') {
                $url = str_replace('{' . $parameter['name'] . '}', rawurlencode($value), $url);
            } elseif ($parameter['in'] === 'query') {
                $query[] = $parameter['name'] . '=' . $value;
            }
        }

        $lines = [];
        $target = '"' . $baseUrl . $url . '"';
        if ($method === 'GET' && $query !== []) {
            $lines[] = 'curl -G ' . $target;
        } elseif ($method === 'GET') {
            $lines[] = 'curl ' . $target;
        } else {
            $suffix = $query === [] ? '' : '?' . implode('&', array_map(
                static function (string $pair): string {
                    [$name, $value] = explode('=', $pair, 2);
                    return $name . '=' . rawurlencode($value);
                },
                $query
            ));
            $lines[] = 'curl -X ' . $method . ' "' . $baseUrl . $url . $suffix . '"';
        }
        $lines[] = '-H "Authorization: Bearer $TOKEN"';
        if ($method === 'GET') {
            foreach ($query as $pair) {
                $lines[] = '--data-urlencode ' . self::shellQuote($pair);
            }
        }
        foreach ($form as $field) {
            $lines[] = '-F ' . self::shellQuote($field);
        }
        if ($body !== null) {
            $lines[] = '-H "Content-Type: application/json"';
            $lines[] = '-d ' . self::shellQuote(self::json($body));
        }
        return implode(" \\\n  ", $lines);
    }

    private static function shellQuote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
}
