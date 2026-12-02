<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Security;

use InvalidArgumentException;

/**
 * API tokens.
 *
 * A token looks like "gtds_<id>_<secret>". Only a SHA-256 hash of the secret
 * is stored; the secret is 256 bits of CSPRNG output, so a fast hash is
 * sufficient and keeps authentication cheap.
 */
final class TokenStore
{
    public const TOKEN_PATTERN = '/^gtds_([a-f0-9]{12})_([A-Za-z0-9_-]{43})$/';
    private const LAST_USED_RESOLUTION = 60;

    public function __construct(private readonly Storage $storage)
    {
    }

    /**
     * @param list<string> $scopes
     * @param list<string> $allowedIps
     * @return array{id: string, token: string}
     */
    public function create(string $name, array $scopes, array $allowedIps = [], ?int $expiresAt = null, ?int $now = null): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new InvalidArgumentException('Token name must be 1-100 printable characters.');
        }
        $scopes = array_values(array_unique($scopes));
        if ($scopes === []) {
            throw new InvalidArgumentException('At least one scope is required.');
        }
        $unknown = Scopes::unknown($scopes);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown scopes: ' . implode(', ', $unknown));
        }
        foreach ($allowedIps as $range) {
            if (!IpUtils::isValidRange($range)) {
                throw new InvalidArgumentException("Invalid IP address or CIDR block: {$range}");
            }
        }
        $now ??= time();
        if ($expiresAt !== null && $expiresAt <= $now) {
            throw new InvalidArgumentException('Token expiry must be in the future.');
        }

        $id = bin2hex(random_bytes(6));
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->storage->execute(
            'INSERT INTO tokens (id, name, secret_hash, scopes, allowed_ips, created_at, expires_at)
             VALUES (:id, :name, :hash, :scopes, :ips, :created, :expires)',
            [
                'id' => $id,
                'name' => $name,
                'hash' => hash('sha256', $secret),
                'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR),
                'ips' => json_encode(array_values($allowedIps), JSON_THROW_ON_ERROR),
                'created' => $now,
                'expires' => $expiresAt,
            ]
        );

        return ['id' => $id, 'token' => "gtds_{$id}_{$secret}"];
    }

    /** True when at least one token can still authenticate. */
    public function hasUsableTokens(?int $now = null): bool
    {
        $rows = $this->storage->select(
            'SELECT 1 FROM tokens WHERE revoked_at IS NULL AND (expires_at IS NULL OR expires_at > :now) LIMIT 1',
            ['now' => $now ?? time()]
        );
        return $rows !== [];
    }

    /**
     * Verifies a presented token.
     *
     * @return array{status: 'ok', principal: Principal}|array{status: 'invalid'|'ip_not_allowed'}
     */
    public function verify(string $presented, string $clientIp, ?int $now = null): array
    {
        if (preg_match(self::TOKEN_PATTERN, $presented, $matches) !== 1) {
            return ['status' => 'invalid'];
        }
        $now ??= time();
        $row = $this->storage->select('SELECT * FROM tokens WHERE id = :id', ['id' => $matches[1]])[0] ?? null;

        // Always run the comparison so a missing id costs the same as a wrong secret.
        $expectedHash = is_array($row) ? (string)$row['secret_hash'] : str_repeat('0', 64);
        $hashMatches = hash_equals($expectedHash, hash('sha256', $matches[2]));
        if (
            !is_array($row) || !$hashMatches
            || $row['revoked_at'] !== null
            || ($row['expires_at'] !== null && (int)$row['expires_at'] <= $now)
        ) {
            return ['status' => 'invalid'];
        }

        $allowedIps = self::decodeList((string)$row['allowed_ips']);
        if ($allowedIps !== [] && !IpUtils::matchesAny($clientIp, $allowedIps)) {
            return ['status' => 'ip_not_allowed'];
        }

        if ((int)($row['last_used_at'] ?? 0) < $now - self::LAST_USED_RESOLUTION || $row['last_used_ip'] !== $clientIp) {
            $this->storage->execute(
                'UPDATE tokens SET last_used_at = :now, last_used_ip = :ip WHERE id = :id',
                ['now' => $now, 'ip' => $clientIp, 'id' => (string)$row['id']]
            );
        }

        return [
            'status' => 'ok',
            'principal' => new Principal(
                (string)$row['id'],
                (string)$row['name'],
                self::decodeList((string)$row['scopes']),
                $row['expires_at'] !== null ? (int)$row['expires_at'] : null,
                $clientIp,
            ),
        ];
    }

    /** @return list<array<string, mixed>> token metadata, never secrets */
    public function all(): array
    {
        $rows = $this->storage->select(
            'SELECT id, name, scopes, allowed_ips, created_at, expires_at, last_used_at, last_used_ip, revoked_at
             FROM tokens ORDER BY created_at ASC, id ASC'
        );
        foreach ($rows as &$row) {
            $row['scopes'] = self::decodeList((string)$row['scopes']);
            $row['allowed_ips'] = self::decodeList((string)$row['allowed_ips']);
        }
        unset($row);
        return $rows;
    }

    public function revoke(string $id, ?int $now = null): bool
    {
        return $this->storage->execute(
            'UPDATE tokens SET revoked_at = :now WHERE id = :id AND revoked_at IS NULL',
            ['now' => $now ?? time(), 'id' => $id]
        ) > 0;
    }

    /** @return list<string> */
    private static function decodeList(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }
}
