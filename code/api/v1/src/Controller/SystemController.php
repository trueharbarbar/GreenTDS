<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Controller;

use BackupManager;
use DatabaseMaintenance;
use DatabaseMaintenanceBusyException;
use InvalidArgumentException;
use RuntimeException;
use SettingsManager;
use SQLite3;
use SystemStatus;
use GreenTds\ManagementApi\Context;
use GreenTds\ManagementApi\Http\ApiException;
use GreenTds\ManagementApi\Http\JsonResponse;
use GreenTds\ManagementApi\Http\Request;
use GreenTds\ManagementApi\Kernel;
use GreenTds\ManagementApi\Support\DateRange;
use GreenTds\ManagementApi\Support\Input;
use GreenTdsLogger;
use GreenTdsLogReader;

/**
 * Server-level operations: status, logs, backups, database maintenance, audit.
 */
final class SystemController
{
    private const PREVIEW_TTL = 600;
    private const POSTBACK_SOURCES = ['postback.incoming', 'postback.outgoing'];

    public function __construct(private readonly Context $context)
    {
    }

    public function status(Request $request): JsonResponse
    {
        $root = $this->context->trackerRoot;
        $refresh = Input::bool($request->query(), 'refresh');
        return JsonResponse::ok([
            'version' => [
                'tracker' => trim((string)@file_get_contents($this->context->adminDir . '/version.txt')),
                'managementApi' => Kernel::VERSION,
                'geoBases' => trim((string)@file_get_contents($root . '/bases/update.txt')) ?: null,
                'php' => PHP_VERSION,
                'sqlite' => SQLite3::version()['versionString'],
            ],
            'resources' => (new SystemStatus($root, $this->context->trackerSettings))->get($refresh),
        ]);
    }

    /** Structured server or postback log, newest first, cursor-paginated. */
    public function logs(Request $request): JsonResponse
    {
        $query = $request->query();
        $timezone = $this->context->commonTimezone();
        $today = (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))->format('Y-m-d');
        $from = (string)Input::string($query, 'from', 10, false, $today);
        $to = (string)Input::string($query, 'to', 10, false, $from);

        $view = (string)Input::enum($query, 'view', ['server', 'postbacks'], 'server');
        $levels = Input::stringList($query, 'levels', 4, 16) ?: ['info', 'warning', 'error'];
        if (array_diff($levels, GreenTdsLogger::LEVELS) !== []) {
            throw Input::invalid('levels', 'must be a subset of: ' . implode(', ', GreenTdsLogger::LEVELS));
        }
        $sources = Input::stringList($query, 'sources', 50, 64);
        if ($view === 'postbacks') {
            $sources = array_values(array_intersect(self::POSTBACK_SOURCES, $sources)) ?: self::POSTBACK_SOURCES;
        }

        try {
            $result = (new GreenTdsLogReader($this->context->trackerRoot))->query(
                $from,
                $to,
                $levels,
                $sources,
                trim((string)Input::string($query, 'search', 200, false, '')),
                Input::string($query, 'cursor', 64),
                (int)Input::int($query, 'limit', 1, GreenTdsLogReader::PAGE_SIZE, 100),
            );
        } catch (InvalidArgumentException $exception) {
            throw ApiException::validation($exception->getMessage());
        }

        return JsonResponse::ok($result['entries'], [
            'from' => $from,
            'to' => $to,
            'view' => $view,
            'nextCursor' => $result['nextCursor'],
            'countsByLevel' => $result['counts'],
            'availableSources' => $result['sources'],
            'malformedLines' => $result['malformed'],
        ]);
    }

    public function audit(Request $request): JsonResponse
    {
        $query = $request->query();
        $page = $this->context->audit->page(
            (int)Input::int($query, 'limit', 1, 500, 100),
            Input::int($query, 'before', 1, PHP_INT_MAX),
            Input::string($query, 'tokenId', 12),
        );
        return JsonResponse::ok($page['entries'], ['nextBefore' => $page['nextBefore']]);
    }

    /** Checks whether a domain already points at this server (directly or through Cloudflare). */
    public function domainCheck(Request $request): JsonResponse
    {
        $domain = strtolower(trim((string)Input::string($request->query(), 'domain', 253, true)));
        $domain = rtrim((string)preg_replace('#^https?://#', '', $domain), '/');
        if (preg_match('/^(\*\.)?([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}(:\d{1,5})?$/', $domain) !== 1) {
            throw Input::invalid('domain', 'must be a host name, optionally with a leading "*." or a port');
        }
        if (str_starts_with($domain, '*.')) {
            return JsonResponse::ok(['domain' => $domain, 'wildcard' => true, 'resolves' => null, 'cloudflare' => null, 'ip' => null]);
        }

        $host = explode(':', $domain)[0];
        $serverIp = $request->server('SERVER_ADDR') ?: null;
        $records = @dns_get_record($host, DNS_A);
        $resolvedIp = is_array($records) && isset($records[0]['ip']) ? (string)$records[0]['ip'] : null;
        $cloudflare = $resolvedIp !== null && is_cloudflare_ip($resolvedIp);

        return JsonResponse::ok([
            'domain' => $domain,
            'wildcard' => false,
            'resolves' => $resolvedIp !== null && ($cloudflare || $resolvedIp === $serverIp),
            'cloudflare' => $cloudflare,
            'ip' => $resolvedIp,
            'serverIp' => $serverIp,
        ]);
    }

    public function backups(): JsonResponse
    {
        $manager = $this->backupManager();
        $operation = $manager->latestOperation();
        $running = is_array($operation) && ($operation['status'] ?? '') === 'running';
        return JsonResponse::ok(
            // While an operation holds the backup lock the list cannot be read.
            $running ? null : $manager->list(),
            [
                'limits' => [
                    BackupManager::MODE_FULL => BackupManager::MAX_BACKUPS_PER_MODE,
                    BackupManager::MODE_QUICK => BackupManager::MAX_BACKUPS_PER_MODE,
                ],
                'databaseBytes' => $manager->databaseBytes(),
                'operation' => $operation,
            ]
        );
    }

    public function createBackup(Request $request): JsonResponse
    {
        $body = $request->json();
        Input::rejectUnknown($body, ['mode', 'operationId']);
        $mode = (string)Input::enum($body, 'mode', [BackupManager::MODE_FULL, BackupManager::MODE_QUICK], BackupManager::MODE_FULL);
        $operationId = self::operationId($body);

        return self::operation(fn(): JsonResponse => JsonResponse::created(
            $this->backupManager()->create('manual', ['source' => 'management-api'], $mode, $operationId)
        ));
    }

    /** @param array<string, string> $params */
    public function deleteBackup(Request $request, array $params): JsonResponse
    {
        self::assertBackupId($params['backupId']);
        return self::operation(function () use ($params): JsonResponse {
            $this->backupManager()->delete($params['backupId']);
            return JsonResponse::noContent();
        });
    }

    /**
     * Replaces the tracker's code, settings and database with a backup.
     * A safety backup of the current state is taken first.
     *
     * @param array<string, string> $params
     */
    public function restoreBackup(Request $request, array $params): JsonResponse
    {
        self::assertBackupId($params['backupId']);
        $body = $request->json();
        Input::rejectUnknown($body, ['confirmation', 'operationId']);
        if (($body['confirmation'] ?? null) !== 'RESTORE') {
            throw ApiException::validation("Set 'confirmation' to \"RESTORE\" to replace the current system with this backup.");
        }
        $operationId = self::operationId($body);

        return self::operation(function () use ($params, $operationId): JsonResponse {
            $restored = $this->backupManager()->restore($params['backupId'], true, $operationId);
            return JsonResponse::ok(['restored' => $params['backupId'], 'safetyBackup' => $restored['safetyBackup'] ?? null]);
        });
    }

    /** @param array<string, string> $params */
    public function backupOperation(Request $request, array $params): JsonResponse
    {
        try {
            return JsonResponse::ok($this->backupManager()->operationStatus($params['operationId']));
        } catch (InvalidArgumentException) {
            throw ApiException::notFound('Backup operation not found.');
        }
    }

    /** Stored statistics per campaign for a period, plus database size metrics. */
    public function database(Request $request): JsonResponse
    {
        $range = DateRange::fromInput($request->query(), $this->context->commonTimezone());
        return self::operation(function () use ($range): JsonResponse {
            $service = $this->maintenance();
            $summary = $service->summary($range->start, $range->end);
            try {
                $summary['activeJob'] = $service->activeJobStatus($this->owner());
            } catch (RuntimeException) {
                $summary['activeJob'] = ['status' => 'owned_by_another_session'];
            }
            return JsonResponse::ok($summary, $range->toArray());
        });
    }

    /**
     * Step 1 of deleting statistics: shows what would be removed and issues a
     * short-lived token that step 2 must present for the very same selection.
     */
    public function cleanupPreview(Request $request): JsonResponse
    {
        $body = $request->json();
        [$campaignIds, $includeTrafficback, $range] = $this->readSelection($body, []);

        return self::operation(function () use ($campaignIds, $includeTrafficback, $range): JsonResponse {
            $preview = $this->maintenance()->preview($campaignIds, $includeTrafficback, $range->start, $range->end);
            $token = bin2hex(random_bytes(24));
            $this->context->storage->execute(
                'INSERT INTO cleanup_previews (token_id, preview_hash, selection_digest, expires_at)
                 VALUES (:token, :hash, :digest, :expires)
                 ON CONFLICT(token_id) DO UPDATE SET preview_hash = excluded.preview_hash,
                     selection_digest = excluded.selection_digest, expires_at = excluded.expires_at',
                [
                    'token' => $this->context->principal->tokenId,
                    'hash' => hash('sha256', $token),
                    'digest' => self::selectionDigest($campaignIds, $includeTrafficback, $range),
                    'expires' => time() + self::PREVIEW_TTL,
                ]
            );
            return JsonResponse::ok(['preview' => $preview, 'previewToken' => $token, 'expiresIn' => self::PREVIEW_TTL]);
        });
    }

    /** Step 2: starts the irreversible cleanup job for a previewed selection. */
    public function cleanupStart(Request $request): JsonResponse
    {
        $body = $request->json();
        [$campaignIds, $includeTrafficback, $range] = $this->readSelection($body, ['previewToken', 'confirmation']);
        if (($body['confirmation'] ?? null) !== 'DELETE') {
            throw ApiException::validation("Set 'confirmation' to \"DELETE\" to confirm irreversible cleanup.");
        }
        $previewToken = (string)Input::string($body, 'previewToken', 64, true);

        $storage = $this->context->storage;
        $tokenId = $this->context->principal->tokenId;
        $stored = $storage->select('SELECT * FROM cleanup_previews WHERE token_id = :token', ['token' => $tokenId])[0] ?? null;
        $storage->execute('DELETE FROM cleanup_previews WHERE token_id = :token', ['token' => $tokenId]);
        if (
            !is_array($stored)
            || (int)$stored['expires_at'] < time()
            || !hash_equals((string)$stored['preview_hash'], hash('sha256', $previewToken))
            || !hash_equals((string)$stored['selection_digest'], self::selectionDigest($campaignIds, $includeTrafficback, $range))
        ) {
            throw ApiException::conflict('Cleanup preview expired or does not match this selection. Request a new preview.', [], 'preview_mismatch');
        }

        return self::operation(fn(): JsonResponse => JsonResponse::created(
            $this->maintenance()->startCleanup($campaignIds, $includeTrafficback, $range->start, $range->end, $this->owner())
        ));
    }

    public function currentJob(): JsonResponse
    {
        return self::operation(fn(): JsonResponse => JsonResponse::ok($this->maintenance()->status($this->owner())));
    }

    /**
     * Deletes the next batch of a cleanup job. Call repeatedly until the job leaves the "deleting" state.
     *
     * @param array<string, string> $params
     */
    public function jobBatch(Request $request, array $params): JsonResponse
    {
        return self::operation(fn(): JsonResponse => JsonResponse::ok(
            $this->maintenance()->runBatch(self::jobId($params), $this->owner())
        ));
    }

    /** @param array<string, string> $params */
    public function jobCancel(Request $request, array $params): JsonResponse
    {
        return self::operation(fn(): JsonResponse => JsonResponse::ok(
            $this->maintenance()->cancel(self::jobId($params), $this->owner())
        ));
    }

    /**
     * Compacts the database file: finishes the given cleanup job, or runs standalone when no job id is sent.
     */
    public function compact(Request $request): JsonResponse
    {
        $body = $request->json();
        Input::rejectUnknown($body, ['jobId']);
        $jobId = Input::string($body, 'jobId', 64);

        return self::operation(function () use ($jobId): JsonResponse {
            $service = $this->maintenance();
            if ($jobId === null || $jobId === '') {
                $jobId = (string)$service->startStandaloneCompaction($this->owner())['id'];
            }
            return JsonResponse::ok($service->compact($jobId, $this->owner()));
        });
    }

    /**
     * Runs a backup or maintenance operation and translates its failures.
     * These endpoints need system access, so the service's own message is passed on.
     *
     * @param callable(): JsonResponse $operation
     */
    private static function operation(callable $operation): JsonResponse
    {
        try {
            return $operation();
        } catch (DatabaseMaintenanceBusyException $exception) {
            throw ApiException::conflict($exception->getMessage(), ['retryable' => true], 'busy');
        } catch (InvalidArgumentException $exception) {
            if (str_ends_with($exception->getMessage(), 'not found')) {
                throw ApiException::notFound($exception->getMessage() . '.');
            }
            throw ApiException::validation($exception->getMessage());
        } catch (RuntimeException $exception) {
            if (str_ends_with($exception->getMessage(), 'not found')) {
                throw ApiException::notFound($exception->getMessage() . '.');
            }
            if (function_exists('gtds_log')) {
                @gtds_log('error', 'mgmt-api', $exception->getMessage(), ['action' => 'system-operation']);
            }
            throw new ApiException(500, 'operation_failed', $exception->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string> $extraFields
     * @return array{0: list<int>, 1: bool, 2: DateRange}
     */
    private function readSelection(array $body, array $extraFields): array
    {
        Input::rejectUnknown($body, array_merge(['campaignIds', 'includeTrafficback', 'from', 'to', 'timezone'], $extraFields));
        if (!isset($body['from'], $body['to'])) {
            throw ApiException::validation("Both 'from' and 'to' are required for a cleanup selection.");
        }
        $rawIds = $body['campaignIds'] ?? [];
        if (!is_array($rawIds) || !array_is_list($rawIds) || count($rawIds) > 1000) {
            throw Input::invalid('campaignIds', 'must be a list of campaign ids');
        }
        $ids = [];
        foreach ($rawIds as $id) {
            if (!is_int($id) || $id < 1) {
                throw Input::invalid('campaignIds', 'must contain positive integers');
            }
            $ids[$id] = $id;
        }
        sort($ids, SORT_NUMERIC);
        return [
            array_values($ids),
            Input::bool($body, 'includeTrafficback'),
            DateRange::fromInput($body, $this->context->commonTimezone()),
        ];
    }

    /** @param list<int> $campaignIds */
    private static function selectionDigest(array $campaignIds, bool $includeTrafficback, DateRange $range): string
    {
        return hash('sha256', json_encode([$campaignIds, $includeTrafficback, $range->start, $range->end], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $body */
    private static function operationId(array $body): ?string
    {
        $operationId = Input::string($body, 'operationId', 64);
        if ($operationId !== null && preg_match('/^[A-Za-z0-9-]{16,64}$/', $operationId) !== 1) {
            throw Input::invalid('operationId', 'must be 16-64 letters, digits or hyphens');
        }
        return $operationId;
    }

    private static function assertBackupId(string $backupId): void
    {
        if (preg_match('/^greentds_[A-Za-z0-9_-]{1,120}\.bak$/', $backupId) !== 1) {
            throw ApiException::notFound('Backup not found.');
        }
    }

    /** @param array<string, string> $params */
    private static function jobId(array $params): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $params['jobId']) !== 1) {
            throw ApiException::notFound('Maintenance job not found.');
        }
        return $params['jobId'];
    }

    /** Maintenance jobs belong to the token that started them. */
    private function owner(): string
    {
        return 'mgmt-api:' . $this->context->principal->tokenId;
    }

    private function backupManager(): BackupManager
    {
        $root = $this->context->trackerRoot;
        return new BackupManager($root, (new SettingsManager($root))->load());
    }

    private function maintenance(): DatabaseMaintenance
    {
        return new DatabaseMaintenance($this->context->trackerRoot, $this->context->trackerSettings);
    }
}
