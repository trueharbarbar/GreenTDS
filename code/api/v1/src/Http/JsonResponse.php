<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Http;

/**
 * A JSON response. Controllers return it, the kernel sends it.
 */
final class JsonResponse
{
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * @param array<string, mixed>|null $body null sends an empty body (204)
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly ?array $body,
        public readonly array $headers = [],
    ) {
    }

    /** @param array<string, mixed> $meta */
    public static function ok(mixed $data, array $meta = []): self
    {
        return new self(200, self::envelope($data, $meta));
    }

    /** @param array<string, string> $headers */
    public static function created(mixed $data, array $headers = []): self
    {
        return new self(201, self::envelope($data, []), $headers);
    }

    public static function noContent(): self
    {
        return new self(204, null);
    }

    public static function error(ApiException $exception): self
    {
        $error = ['code' => $exception->errorCode, 'message' => $exception->getMessage()];
        if ($exception->details !== []) {
            $error['details'] = $exception->details;
        }
        return new self($exception->status, ['error' => $error], $exception->headers);
    }

    /** @param array<string, string> $extraHeaders */
    public function send(string $requestId, array $extraHeaders = []): void
    {
        http_response_code($this->status);
        $headers = [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
            'X-Request-Id' => $requestId,
        ] + $extraHeaders + $this->headers;
        foreach ($headers as $name => $value) {
            header($name . ': ' . str_replace(["\r", "\n"], '', $value));
        }

        if ($this->body === null) {
            return;
        }

        $body = $this->body;
        if (isset($body['error']) && is_array($body['error'])) {
            $body['requestId'] = $requestId;
        }
        $json = json_encode($body, self::JSON_FLAGS);
        if ($json === false) {
            http_response_code(500);
            $json = '{"error":{"code":"internal_error","message":"Response could not be encoded."}}';
        }
        header('Content-Type: application/json; charset=utf-8');
        echo $json;
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private static function envelope(mixed $data, array $meta): array
    {
        return $meta === [] ? ['data' => $data] : ['data' => $data, 'meta' => $meta];
    }
}
