<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Security;

/**
 * Fixed-window counters kept in the module database.
 */
final class RateLimiter
{
    public function __construct(private readonly Storage $storage)
    {
    }

    /**
     * Counts one event and reports whether the bucket is still within its limit.
     *
     * @return array{allowed: bool, limit: int, remaining: int, resetAt: int}
     */
    public function hit(string $bucket, int $limit, int $windowSeconds, ?int $now = null): array
    {
        $now ??= time();
        return $this->storage->transaction(function () use ($bucket, $limit, $windowSeconds, $now): array {
            $state = $this->read($bucket, $windowSeconds, $now);
            $hits = $state['hits'] + 1;
            $this->storage->execute(
                'INSERT INTO rate_limits (bucket, window_start, hits) VALUES (:bucket, :start, :hits)
                 ON CONFLICT(bucket) DO UPDATE SET window_start = excluded.window_start, hits = excluded.hits',
                ['bucket' => $bucket, 'start' => $state['windowStart'], 'hits' => $hits]
            );
            return [
                'allowed' => $hits <= $limit,
                'limit' => $limit,
                'remaining' => max(0, $limit - $hits),
                'resetAt' => $state['windowStart'] + $windowSeconds,
            ];
        });
    }

    /**
     * Seconds until the bucket unlocks, or 0 when it is not over its limit.
     */
    public function retryAfter(string $bucket, int $limit, int $windowSeconds, ?int $now = null): int
    {
        $now ??= time();
        $state = $this->read($bucket, $windowSeconds, $now);
        if ($state['hits'] < $limit) {
            return 0;
        }
        return max(1, $state['windowStart'] + $windowSeconds - $now);
    }

    public function reset(string $bucket): void
    {
        $this->storage->execute('DELETE FROM rate_limits WHERE bucket = :bucket', ['bucket' => $bucket]);
    }

    /** Removes counters whose window ended long ago. */
    public function prune(int $olderThanSeconds = 86400, ?int $now = null): void
    {
        $this->storage->execute(
            'DELETE FROM rate_limits WHERE window_start < :threshold',
            ['threshold' => ($now ?? time()) - $olderThanSeconds]
        );
    }

    /** @return array{windowStart: int, hits: int} */
    private function read(string $bucket, int $windowSeconds, int $now): array
    {
        $row = $this->storage->select(
            'SELECT window_start, hits FROM rate_limits WHERE bucket = :bucket',
            ['bucket' => $bucket]
        )[0] ?? null;
        if (!is_array($row) || (int)$row['window_start'] + $windowSeconds <= $now) {
            return ['windowStart' => $now, 'hits' => 0];
        }
        return ['windowStart' => (int)$row['window_start'], 'hits' => (int)$row['hits']];
    }
}
