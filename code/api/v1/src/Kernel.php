<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi;

use Db;
use Throwable;
use GreenTds\ManagementApi\Http\ApiException;
use GreenTds\ManagementApi\Http\JsonResponse;
use GreenTds\ManagementApi\Http\Request;
use GreenTds\ManagementApi\Http\Router;
use GreenTds\ManagementApi\Security\AuditLog;
use GreenTds\ManagementApi\Security\IpUtils;
use GreenTds\ManagementApi\Security\Principal;
use GreenTds\ManagementApi\Security\RateLimiter;
use GreenTds\ManagementApi\Security\Storage;
use GreenTds\ManagementApi\Security\TokenStore;

/**
 * Request lifecycle: gatekeeping, authentication, routing, error handling.
 *
 * Nothing from the tracker itself is loaded until the caller has presented a
 * valid token, so unauthenticated traffic only ever touches this module.
 */
final class Kernel
{
    public const VERSION = '1.0.0';

    /** Tracker scripts that double as libraries and therefore must not run their HTTP handler when included. */
    private const GUARDED_ADMIN_SCRIPTS = [
        'campeditor.php' => 'function campeditor_handle_request',
        'clmnseditor.php' => 'function clmnseditor_handle_request',
    ];

    private string $requestId;
    private ?Request $request = null;
    private ?Principal $principal = null;
    private ?Storage $storage = null;
    private bool $responseSent = false;
    /** @var array<string, string> */
    private array $rateHeaders = [];

    private function __construct(
        private readonly string $moduleDir,
        private readonly string $trackerRoot,
    ) {
        $this->requestId = bin2hex(random_bytes(8));
    }

    public static function boot(string $moduleDir, string $trackerRoot): self
    {
        ini_set('display_errors', '0');
        header_remove('X-Powered-By');
        // Tracker code may print warnings or debug text; never let it leak into a JSON response.
        ob_start();

        $kernel = new self($moduleDir, $trackerRoot);
        register_shutdown_function(static function () use ($kernel): void {
            $kernel->handleShutdown();
        });
        return $kernel;
    }

    /**
     * Runs every check that precedes loading tracker code.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $files
     * @param array<string, mixed> $post
     * @return bool true when the caller is authenticated; false when a response has already been sent
     */
    public function authenticate(array $server, array $files, array $post): bool
    {
        try {
            $config = Config::load($this->moduleDir);
            $storage = new Storage(Storage::pathFor($this->trackerRoot));
            // Switched off, or no token issued yet: answer like any missing page.
            if (!$config->bool('enabled') || !$storage->exists()) {
                $this->sendDormant();
                return false;
            }
            $tokens = new TokenStore($storage);
            if (!$tokens->hasUsableTokens()) {
                $this->sendDormant();
                return false;
            }
            $this->storage = $storage;

            $request = Request::fromGlobals($server, $files, $post, $config->int('maxBodyBytes'));
            $this->request = $request;

            $allowedHosts = array_map('strtolower', $config->stringList('allowedHosts'));
            if ($allowedHosts !== [] && !in_array($request->host(), $allowedHosts, true)) {
                throw ApiException::notFound();
            }

            $clientIp = IpUtils::resolveClient(
                $request->server('REMOTE_ADDR'),
                $request->header('cf-connecting-ip'),
                $request->header('x-forwarded-for'),
                $config->stringList('trustedProxies'),
            );
            if ($clientIp === '') {
                throw ApiException::forbidden('Client address could not be determined.');
            }

            if ($config->bool('requireHttps') && !$request->isSecure() && !IpUtils::isPrivate($clientIp)) {
                throw ApiException::forbidden('The Management API is available over HTTPS only.', 'https_required');
            }

            $limiter = new RateLimiter($storage);
            $failureBucket = 'authfail:' . $clientIp;
            $failureLimit = $config->int('rateLimit.authFailures');
            $failureWindow = $config->int('rateLimit.authFailureWindow');

            $presented = self::extractToken($request);
            $verification = $presented === null ? ['status' => 'invalid'] : $tokens->verify($presented, $clientIp);
            if ($verification['status'] !== 'ok') {
                // The lockout only ever answers failed attempts. A valid token is never
                // locked out, otherwise anyone sharing the client's address (a NAT, a
                // reverse proxy) could block the API by sending garbage. Guessing through
                // the lockout is not a concern with 256-bit secrets.
                $lockedFor = $limiter->retryAfter($failureBucket, $failureLimit, $failureWindow);
                if ($lockedFor > 0) {
                    throw ApiException::tooManyRequests($lockedFor, 'Too many failed authentication attempts.');
                }
                $limiter->hit($failureBucket, $failureLimit, $failureWindow);
                (new AuditLog($storage))->record(
                    $this->requestId,
                    null,
                    $clientIp,
                    $request->method,
                    $request->path(),
                    $verification['status'] === 'ip_not_allowed' ? 403 : 401,
                    $presented === null ? 'no token presented' : 'token rejected: ' . $verification['status'],
                );
                throw $verification['status'] === 'ip_not_allowed'
                    ? ApiException::forbidden('This token cannot be used from your address.', 'ip_not_allowed')
                    : ApiException::unauthorized();
            }
            /** @var Principal $principal */
            $principal = $verification['principal'];

            $quota = $limiter->hit('token:' . $principal->tokenId, $config->int('rateLimit.requestsPerMinute'), 60);
            $this->rateHeaders = [
                'RateLimit-Limit' => (string)$quota['limit'],
                'RateLimit-Remaining' => (string)$quota['remaining'],
                'RateLimit-Reset' => (string)max(0, $quota['resetAt'] - time()),
            ];
            if (!$quota['allowed']) {
                throw ApiException::tooManyRequests(max(1, $quota['resetAt'] - time()));
            }

            if (random_int(1, 200) === 1) {
                $limiter->prune();
                (new AuditLog($storage))->prune($config->int('auditRetentionDays'));
            }

            $this->principal = $principal;
            return true;
        } catch (ApiException $exception) {
            $this->send(JsonResponse::error($exception));
        } catch (Throwable $exception) {
            $this->reportFailure($exception);
        }
        return false;
    }

    /**
     * Lists the tracker files the API builds on, after checking that including
     * them is safe.
     *
     * @return list<string>|null null when a response has already been sent
     */
    public function trackerFiles(string $adminDir): ?array
    {
        try {
            foreach (self::GUARDED_ADMIN_SCRIPTS as $script => $marker) {
                $source = @file_get_contents($adminDir . DIRECTORY_SEPARATOR . $script);
                if (!is_string($source) || !str_contains($source, $marker)) {
                    throw ApiException::unavailable(
                        "The Management API is not compatible with this GreenTDS build ({$script} lacks its include guard)."
                    );
                }
            }
            return [
                $this->trackerRoot . '/logging.php',
                $this->trackerRoot . '/db/db.php',
                $this->trackerRoot . '/campaign.php',
                $this->trackerRoot . '/bases/ipcountry.php',
                $this->trackerRoot . '/plugins/registry.php',
                $this->trackerRoot . '/backupmanager.php',
                $this->trackerRoot . '/databasemaintenance.php',
                $this->trackerRoot . '/systemstatus.php',
                $adminDir . '/campaignvalidation.php',
                $adminDir . '/campeditor.php',
                $adminDir . '/clmnseditor.php',
                $adminDir . '/clmns.php',
            ];
        } catch (ApiException $exception) {
            $this->send(JsonResponse::error($exception));
        } catch (Throwable $exception) {
            $this->reportFailure($exception);
        }
        return null;
    }

    /**
     * Routes the authenticated request to its controller.
     *
     * @param array<string, mixed> $trackerSettings
     */
    public function dispatch(Db $db, array $trackerSettings, string $adminDir): void
    {
        $request = $this->request;
        $principal = $this->principal;
        $storage = $this->storage;
        if ($request === null || $principal === null || $storage === null) {
            $this->reportFailure(new \LogicException('dispatch() called before authenticate()'));
            return;
        }

        $audit = new AuditLog($storage);
        $audited = false;
        try {
            $context = new Context(
                $db,
                $trackerSettings,
                $this->trackerRoot,
                $adminDir,
                Config::load($this->moduleDir),
                $storage,
                $audit,
                $principal,
            );
            $router = new Router();
            Routes::register($router, $context, $this->moduleDir);

            $route = $router->match($request);
            // Write routes are audited whatever the outcome, including refused attempts.
            $audited = $route['scope'] !== null && str_ends_with($route['scope'], ':write');
            if ($route['scope'] !== null && !$principal->can($route['scope'])) {
                throw new ApiException(
                    403,
                    'insufficient_scope',
                    "This token lacks the '{$route['scope']}' permission.",
                    ['requiredScope' => $route['scope']]
                );
            }

            $response = ($route['handler'])($request, $route['params']);
        } catch (ApiException $exception) {
            $response = JsonResponse::error($exception);
        } catch (Throwable $exception) {
            $this->auditSafely($audit, $audited, 500);
            $this->reportFailure($exception);
            return;
        }

        $this->auditSafely($audit, $audited, $response->status);
        $this->send($response);
    }

    private function auditSafely(AuditLog $audit, bool $audited, int $status): void
    {
        if (!$audited || $this->request === null || $this->principal === null) {
            return;
        }
        try {
            $audit->record(
                $this->requestId,
                $this->principal->tokenId,
                $this->principal->ip,
                $this->request->method,
                $this->request->path(),
                $status,
            );
        } catch (Throwable $exception) {
            error_log('GreenTDS Management API: audit write failed: ' . $exception->getMessage());
        }
    }

    private static function extractToken(Request $request): ?string
    {
        $authorization = (string)$request->header('authorization');
        if (preg_match('/^Bearer\s+(\S+)$/i', trim($authorization), $matches) === 1) {
            return $matches[1];
        }
        $apiKey = trim((string)$request->header('x-api-key'));
        return $apiKey !== '' ? $apiKey : null;
    }

    private function send(JsonResponse $response): void
    {
        if ($this->responseSent) {
            return;
        }
        $this->responseSent = true;
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $response->send($this->requestId, $this->rateHeaders);
    }

    /** A bare 404 that reveals nothing about the API being installed. */
    private function sendDormant(): void
    {
        $this->responseSent = true;
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo 'Not Found';
    }

    private function reportFailure(Throwable $exception): void
    {
        $summary = sprintf(
            '%s: %s in %s:%d',
            $exception::class,
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine()
        );
        if (function_exists('gtds_log')) {
            @gtds_log('error', 'mgmt-api', $summary, ['requestId' => $this->requestId]);
        } else {
            error_log("GreenTDS Management API [{$this->requestId}]: {$summary}");
        }
        $this->send(JsonResponse::error(new ApiException(500, 'internal_error', 'Internal server error.')));
    }

    /** Turns fatal errors and stray exit() calls in tracker code into a proper JSON error. */
    private function handleShutdown(): void
    {
        if ($this->responseSent) {
            return;
        }
        $error = error_get_last();
        $detail = is_array($error)
            ? "{$error['message']} in {$error['file']}:{$error['line']}"
            : 'request terminated without a response';
        error_log("GreenTDS Management API [{$this->requestId}]: {$detail}");
        if (!headers_sent()) {
            $this->send(JsonResponse::error(new ApiException(500, 'internal_error', 'Internal server error.')));
        }
    }
}
