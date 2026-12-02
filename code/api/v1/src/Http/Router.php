<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Http;

/**
 * Minimal method + path router.
 *
 * Patterns consist of literal segments and placeholders: {name} matches any
 * single segment, {name:int} matches a positive integer.
 */
final class Router
{
    /** @var list<array{method: string, pattern: list<string>, scope: ?string, handler: callable}> */
    private array $routes = [];

    /**
     * @param ?string $scope permission required to call the route; null = any valid token
     * @param callable(Request, array<string, string>): JsonResponse $handler
     */
    public function add(string $method, string $pattern, ?string $scope, callable $handler): void
    {
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern === '/' ? [] : explode('/', trim($pattern, '/')),
            'scope' => $scope,
            'handler' => $handler,
        ];
    }

    /**
     * @return array{scope: ?string, handler: callable, params: array<string, string>}
     */
    public function match(Request $request): array
    {
        $allowedMethods = [];
        foreach ($this->routes as $route) {
            $params = self::matchPattern($route['pattern'], $request->segments);
            if ($params === null) {
                continue;
            }
            if ($route['method'] === $request->method) {
                return ['scope' => $route['scope'], 'handler' => $route['handler'], 'params' => $params];
            }
            $allowedMethods[$route['method']] = true;
        }

        if ($allowedMethods !== []) {
            throw ApiException::methodNotAllowed(array_keys($allowedMethods));
        }
        throw ApiException::notFound('Unknown API endpoint.');
    }

    /**
     * @param list<string> $pattern
     * @param list<string> $segments
     * @return array<string, string>|null
     */
    private static function matchPattern(array $pattern, array $segments): ?array
    {
        if (count($pattern) !== count($segments)) {
            return null;
        }
        $params = [];
        foreach ($pattern as $index => $part) {
            $segment = $segments[$index];
            if ($part !== '' && $part[0] === '{' && str_ends_with($part, '}')) {
                [$name, $type] = array_pad(explode(':', substr($part, 1, -1), 2), 2, 'string');
                if ($type === 'int' && preg_match('/^[1-9]\d{0,9}$/', $segment) !== 1) {
                    return null;
                }
                $params[$name] = $segment;
                continue;
            }
            if ($part !== $segment) {
                return null;
            }
        }
        return $params;
    }
}
