<?php

/**
 * SSRF guard for outbound requests whose target is influenced by the visitor
 * (for example a form action supplied in the request). It rejects anything that
 * is not an http(s) URL resolving to a routable public address, so a request
 * cannot be pointed at loopback, private networks or cloud metadata endpoints.
 */

class SsrfBlockedException extends RuntimeException
{
}

/**
 * True only for an IP address that is globally routable: not loopback, private,
 * link-local, unique-local, multicast, unspecified or otherwise reserved.
 */
function gtds_ip_is_public(string $ip): bool
{
    $ip = trim($ip, '[]');

    // Normalise an IPv4-mapped / -compatible IPv6 address to its IPv4 form so
    // tricks like ::ffff:127.0.0.1 are checked as 127.0.0.1.
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
        $lower = strtolower($ip);
        if (str_starts_with($lower, '::ffff:') || str_starts_with($lower, '::')) {
            $tail = substr($ip, strrpos($ip, ':') + 1);
            if (filter_var($tail, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $ip = $tail;
            }
        }
    }

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        // PHP's own private/reserved filter covers 10/8, 172.16/12, 192.168/16,
        // 127/8, 169.254/16, 0/8, 240/4, etc.
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
        $lower = strtolower($ip);
        // Unspecified and loopback.
        if ($lower === '::' || $lower === '::1') {
            return false;
        }
        // Expand the first hextet to classify well-known reserved blocks.
        $first = hexdec(explode(':', $lower . ':')[0] ?: '0');
        if (($first & 0xFE00) === 0xFC00) { // fc00::/7 unique-local
            return false;
        }
        if (($first & 0xFFC0) === 0xFE80) { // fe80::/10 link-local
            return false;
        }
        if (($first & 0xFF00) === 0xFF00) { // ff00::/8 multicast
            return false;
        }
        // Defer anything else to PHP's reserved-range filter.
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    return false;
}

/**
 * Validate an outbound URL and resolve it to public IP addresses.
 *
 * @return array{host: string, port: int, ips: list<string>}
 * @throws SsrfBlockedException when the URL is not an http(s) URL that resolves
 *         exclusively to routable public addresses.
 */
function gtds_ssrf_validate(string $url): array
{
    $parts = parse_url($url);
    if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
        throw new SsrfBlockedException('URL must be absolute and include a host');
    }

    $scheme = strtolower($parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') {
        throw new SsrfBlockedException('Only http and https URLs are allowed');
    }

    $host = trim($parts['host'], '[]');
    $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
    if ($port < 1 || $port > 65535) {
        throw new SsrfBlockedException('Invalid port');
    }

    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        $ips[] = $host;
    } else {
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
        $v6 = @dns_get_record($host, DNS_AAAA);
        if (is_array($v6)) {
            foreach ($v6 as $record) {
                if (!empty($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }
        $ips = array_values(array_unique($ips));
        if ($ips === []) {
            throw new SsrfBlockedException('Host does not resolve to any address');
        }
    }

    foreach ($ips as $ip) {
        if (!gtds_ip_is_public($ip)) {
            throw new SsrfBlockedException('URL resolves to a non-public address');
        }
    }

    return ['host' => $host, 'port' => $port, 'ips' => $ips];
}

/**
 * cURL options that pin a validated outbound request to the public IPs it was
 * checked against (so DNS cannot be rebound to a private address between the
 * check and the connection) and forbid non-http(s) protocols on redirects.
 *
 * @param array{host: string, port: int, ips: list<string>} $resolved
 * @return array<int, mixed>
 */
function gtds_ssrf_curl_options(array $resolved): array
{
    $options = [
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ];

    $addresses = [];
    foreach ($resolved['ips'] as $ip) {
        $addresses[] = trim($ip, '[]');
    }
    if ($addresses !== []) {
        // All validated addresses must go into ONE entry for this host:port,
        // comma-separated. cURL keeps a single cache entry per host:port, so
        // separate entries would leave only the last address (e.g. an IPv6 on a
        // host with broken IPv6 routing) and hang. With every address present,
        // cURL's Happy Eyeballs picks whichever family actually connects.
        $options[CURLOPT_RESOLVE] = [
            $resolved['host'] . ':' . $resolved['port'] . ':' . implode(',', $addresses),
        ];
    }
    return $options;
}
