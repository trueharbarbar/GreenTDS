<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Security;

/**
 * Append-only trail of state-changing API calls and rejected authentications.
 * Request bodies and tokens are never recorded.
 */
final class AuditLog
{
    private const MAX_PAGE = 500;

    public function __construct(private readonly Storage $storage)
    {
    }

    public function record(
        string $requestId,
        ?string $tokenId,
        string $ip,
        string $method,
        string $path,
        int $status,
        ?string $detail = null,
        ?int $now = null,
    ): void {
        $this->storage->execute(
            'INSERT INTO audit (time, request_id, token_id, ip, method, path, status, detail)
             VALUES (:time, :request, :token, :ip, :method, :path, :status, :detail)',
            [
                'time' => $now ?? time(),
                'request' => $requestId,
                'token' => $tokenId,
                'ip' => $ip,
                'method' => substr($method, 0, 16),
                'path' => mb_substr($path, 0, 512),
                'status' => $status,
                'detail' => $detail === null ? null : mb_substr($detail, 0, 500),
            ]
        );
    }

    /**
     * @return array{entries: list<array<string, mixed>>, nextBefore: ?int}
     */
    public function page(int $limit, ?int $beforeId = null, ?string $tokenId = null): array
    {
        $limit = max(1, min(self::MAX_PAGE, $limit));
        $where = [];
        $params = ['limit' => $limit + 1];
        if ($beforeId !== null) {
            $where[] = 'id < :before';
            $params['before'] = $beforeId;
        }
        if ($tokenId !== null) {
            $where[] = 'token_id = :token';
            $params['token'] = $tokenId;
        }
        $rows = $this->storage->select(
            'SELECT id, time, request_id, token_id, ip, method, path, status, detail FROM audit'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY id DESC LIMIT :limit',
            $params
        );
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        return [
            'entries' => $rows,
            'nextBefore' => $hasMore && $rows !== [] ? (int)$rows[count($rows) - 1]['id'] : null,
        ];
    }

    public function prune(int $retentionDays, ?int $now = null): void
    {
        $this->storage->execute(
            'DELETE FROM audit WHERE time < :threshold',
            ['threshold' => ($now ?? time()) - max(1, $retentionDays) * 86400]
        );
    }
}
