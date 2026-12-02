<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Http;

use JsonException;

/**
 * Read-only view of the incoming HTTP request.
 */
final class Request
{
    public const ROUTE_MARKER = '/api/v1';

    /** @var array<string, mixed>|null */
    private ?array $jsonBody = null;

    /**
     * @param list<string> $segments decoded path segments after the API prefix
     * @param array<string, mixed> $query
     * @param array<string, string> $headers lower-case header name => value
     * @param array<string, mixed> $server
     * @param array<string, mixed> $files
     * @param array<string, mixed> $post
     * @param \Closure(int): string $bodyReader reads at most N bytes of the raw body
     */
    public function __construct(
        public readonly string $method,
        public readonly array $segments,
        private readonly array $query,
        private readonly array $headers,
        private readonly array $server,
        private readonly array $files,
        private readonly array $post,
        private readonly \Closure $bodyReader,
        private readonly int $maxBodyBytes,
    ) {
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $files
     * @param array<string, mixed> $post
     */
    public static function fromGlobals(array $server, array $files, array $post, int $maxBodyBytes): self
    {
        $queryString = (string)($server['QUERY_STRING'] ?? '');
        $query = [];
        parse_str($queryString, $query);

        $headers = [];
        foreach ($server as $key => $value) {
            if (is_string($value) && str_starts_with((string)$key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string)$key, 5)))] = $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
            if (isset($server[$key]) && is_string($server[$key]) && $server[$key] !== '') {
                $headers[$name] = $server[$key];
            }
        }
        // Apache may hide the Authorization header from CGI/FPM unless it is forwarded explicitly.
        if (!isset($headers['authorization']) && is_string($server['REDIRECT_HTTP_AUTHORIZATION'] ?? null)) {
            $headers['authorization'] = $server['REDIRECT_HTTP_AUTHORIZATION'];
        }

        return new self(
            strtoupper((string)($server['REQUEST_METHOD'] ?? 'GET')),
            self::resolveSegments((string)($server['REQUEST_URI'] ?? '/'), $query),
            $query,
            $headers,
            $server,
            $files,
            $post,
            static function (int $limit): string {
                $stream = fopen('php://input', 'rb');
                if ($stream === false) {
                    return '';
                }
                $body = stream_get_contents($stream, $limit);
                fclose($stream);
                return $body === false ? '' : $body;
            },
            $maxBodyBytes,
        );
    }

    /**
     * Extracts the route from the request URI.
     *
     * Two URL forms are supported so the API works with and without URL rewriting:
     *   /api/v1/campaigns/5            (web server routes the prefix to index.php)
     *   /api/v1/index.php?route=/campaigns/5
     *
     * @param array<string, mixed> $query
     * @return list<string>
     */
    public static function resolveSegments(string $requestUri, array $query): array
    {
        $path = parse_url($requestUri, PHP_URL_PATH);
        if (!is_string($path)) {
            throw ApiException::badRequest('Malformed request URI.');
        }
        $markerPosition = strpos($path, self::ROUTE_MARKER);
        if ($markerPosition === false) {
            throw ApiException::notFound();
        }
        $route = substr($path, $markerPosition + strlen(self::ROUTE_MARKER));
        if ($route === '/index.php' || $route === '' || $route === '/') {
            $fromQuery = $query['route'] ?? null;
            $route = is_string($fromQuery) ? $fromQuery : '/';
        }
        if ($route === '' || $route[0] !== '/') {
            throw ApiException::notFound();
        }

        $segments = [];
        foreach (explode('/', trim($route, '/')) as $rawSegment) {
            if ($rawSegment === '') {
                if (trim($route, '/') === '') {
                    break;
                }
                throw ApiException::notFound();
            }
            $segment = rawurldecode($rawSegment);
            if (
                $segment === '.' || $segment === '..'
                || str_contains($segment, '/') || str_contains($segment, '\\')
                || preg_match('/[\x00-\x1F\x7F]/', $segment) === 1
                || !mb_check_encoding($segment, 'UTF-8')
            ) {
                throw ApiException::badRequest('Invalid path segment.');
            }
            $segments[] = $segment;
        }
        return $segments;
    }

    public function path(): string
    {
        return '/' . implode('/', array_map('rawurlencode', $this->segments));
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function server(string $key): string
    {
        $value = $this->server[$key] ?? '';
        return is_scalar($value) ? (string)$value : '';
    }

    /** @return array<string, mixed> */
    public function query(): array
    {
        return $this->query;
    }

    /** @return array<string, mixed> */
    public function post(): array
    {
        return $this->post;
    }

    /** @return array<string, mixed>|null */
    public function file(string $field): ?array
    {
        $file = $this->files[$field] ?? null;
        return is_array($file) && !is_array($file['tmp_name'] ?? null) ? $file : null;
    }

    public function isSecure(): bool
    {
        $https = strtolower($this->server('HTTPS'));
        if ($https !== '' && $https !== 'off') {
            return true;
        }
        if ((int)$this->server('SERVER_PORT') === 443) {
            return true;
        }
        // A client lying about the forwarded scheme only weakens its own connection,
        // so the header is accepted from any peer, as the tracker itself does.
        return strtolower((string)$this->header('x-forwarded-proto')) === 'https'
            || strtolower((string)$this->header('x-forwarded-ssl')) === 'on';
    }

    public function host(): string
    {
        $host = strtolower(trim((string)($this->header('host') ?? $this->server('SERVER_NAME'))));
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;
        return trim($host, '[]');
    }

    /**
     * Decodes the JSON object sent as the request body.
     *
     * @return array<string, mixed>
     */
    public function json(): array
    {
        if ($this->jsonBody !== null) {
            return $this->jsonBody;
        }

        $declaredLength = (int)($this->header('content-length') ?? 0);
        if ($declaredLength > $this->maxBodyBytes) {
            throw ApiException::payloadTooLarge("Request body exceeds {$this->maxBodyBytes} bytes.");
        }
        $raw = ($this->bodyReader)($this->maxBodyBytes + 1);
        if (strlen($raw) > $this->maxBodyBytes) {
            throw ApiException::payloadTooLarge("Request body exceeds {$this->maxBodyBytes} bytes.");
        }
        if (trim($raw) === '') {
            return $this->jsonBody = [];
        }

        $contentType = strtolower(trim(explode(';', (string)$this->header('content-type'))[0]));
        if ($contentType !== 'application/json') {
            throw ApiException::unsupportedMediaType('Request body must be sent as application/json.');
        }

        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $exception) {
            throw ApiException::badRequest('Request body is not valid JSON: ' . $exception->getMessage(), 'invalid_json');
        }
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw ApiException::badRequest('Request body must be a JSON object.', 'invalid_json');
        }
        return $this->jsonBody = $decoded;
    }
}
