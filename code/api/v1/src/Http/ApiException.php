<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Http;

use RuntimeException;

/**
 * An error that is safe to show to the API client as is.
 *
 * Anything else thrown while handling a request is reported as a generic 500
 * and the real message goes to the server log only.
 */
final class ApiException extends RuntimeException
{
    /**
     * @param array<string, mixed> $details
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $message, string $code = 'bad_request'): self
    {
        return new self(400, $code, $message);
    }

    public static function unauthorized(string $message = 'A valid API token is required.'): self
    {
        return new self(401, 'unauthorized', $message, [], ['WWW-Authenticate' => 'Bearer realm="GreenTDS Management API"']);
    }

    public static function forbidden(string $message, string $code = 'forbidden'): self
    {
        return new self(403, $code, $message);
    }

    public static function notFound(string $message = 'Resource not found.'): self
    {
        return new self(404, 'not_found', $message);
    }

    /** @param list<string> $allowed */
    public static function methodNotAllowed(array $allowed): self
    {
        return new self(405, 'method_not_allowed', 'Method not allowed for this resource.', [], ['Allow' => implode(', ', $allowed)]);
    }

    /** @param array<string, mixed> $details */
    public static function conflict(string $message, array $details = [], string $code = 'conflict'): self
    {
        return new self(409, $code, $message, $details);
    }

    public static function payloadTooLarge(string $message): self
    {
        return new self(413, 'payload_too_large', $message);
    }

    public static function unsupportedMediaType(string $message): self
    {
        return new self(415, 'unsupported_media_type', $message);
    }

    /** @param array<string, mixed> $details */
    public static function validation(string $message, array $details = []): self
    {
        return new self(422, 'validation_failed', $message, $details);
    }

    public static function tooManyRequests(int $retryAfter, string $message = 'Too many requests.'): self
    {
        return new self(429, 'rate_limited', $message, ['retryAfter' => $retryAfter], ['Retry-After' => (string)max(1, $retryAfter)]);
    }

    public static function unavailable(string $message): self
    {
        return new self(503, 'unavailable', $message);
    }
}
