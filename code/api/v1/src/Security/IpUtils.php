<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Security;

/**
 * IP address helpers: validation, CIDR matching and client address resolution.
 */
final class IpUtils
{
    public static function isValid(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    /** True for loopback, private and otherwise non-routable addresses. */
    public static function isPrivate(string $ip): bool
    {
        if (!self::isValid($ip)) {
            return false;
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** Validates a single address or CIDR block, e.g. 203.0.113.7 or 10.0.0.0/8. */
    public static function isValidRange(string $range): bool
    {
        [$address, $prefix] = array_pad(explode('/', $range, 2), 2, null);
        if (!self::isValid((string)$address)) {
            return false;
        }
        if ($prefix === null) {
            return true;
        }
        $maxPrefix = str_contains((string)$address, ':') ? 128 : 32;
        return preg_match('/^\d{1,3}$/', $prefix) === 1 && (int)$prefix <= $maxPrefix;
    }

    /** @param list<string> $ranges */
    public static function matchesAny(string $ip, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::matches($ip, $range)) {
                return true;
            }
        }
        return false;
    }

    public static function matches(string $ip, string $range): bool
    {
        if (!self::isValid($ip) || !self::isValidRange($range)) {
            return false;
        }
        [$address, $prefix] = array_pad(explode('/', $range, 2), 2, null);
        $ipBinary = inet_pton($ip);
        $rangeBinary = inet_pton((string)$address);
        if ($ipBinary === false || $rangeBinary === false || strlen($ipBinary) !== strlen($rangeBinary)) {
            return false;
        }

        $bits = $prefix === null ? strlen($ipBinary) * 8 : (int)$prefix;
        $fullBytes = intdiv($bits, 8);
        if ($fullBytes > 0 && substr($ipBinary, 0, $fullBytes) !== substr($rangeBinary, 0, $fullBytes)) {
            return false;
        }
        $remainingBits = $bits % 8;
        if ($remainingBits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
        return (ord($ipBinary[$fullBytes]) & $mask) === (ord($rangeBinary[$fullBytes]) & $mask);
    }

    /**
     * Resolves the client address.
     *
     * Forwarding headers are honoured only when the direct peer is a configured
     * trusted proxy; otherwise the peer address itself is the client.
     *
     * @param list<string> $trustedProxies
     */
    public static function resolveClient(
        string $remoteAddr,
        ?string $cfConnectingIp,
        ?string $forwardedFor,
        array $trustedProxies,
    ): string {
        $remoteAddr = trim($remoteAddr);
        if (!self::isValid($remoteAddr)) {
            return '';
        }
        if ($trustedProxies === [] || !self::matchesAny($remoteAddr, $trustedProxies)) {
            return $remoteAddr;
        }

        $cfConnectingIp = trim((string)$cfConnectingIp);
        if ($cfConnectingIp !== '' && self::isValid($cfConnectingIp)) {
            return $cfConnectingIp;
        }

        // Walk X-Forwarded-For right to left and stop at the first hop we do not operate.
        $hops = array_reverse(array_map('trim', explode(',', (string)$forwardedFor)));
        foreach ($hops as $hop) {
            if ($hop === '' || !self::isValid($hop)) {
                break;
            }
            if (!self::matchesAny($hop, $trustedProxies)) {
                return $hop;
            }
        }
        return $remoteAddr;
    }
}
