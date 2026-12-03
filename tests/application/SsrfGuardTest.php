<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../code/ssrfguard.php';

class SsrfGuardTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function publicIpProvider(): array
    {
        return [
            'google v4' => ['8.8.8.8'],
            'cloudflare v4' => ['1.1.1.1'],
            'cloudflare v6' => ['2606:4700:4700::1111'],
        ];
    }

    /** @dataProvider publicIpProvider */
    public function testPublicAddressesAreAllowed(string $ip): void
    {
        $this->assertTrue(gtds_ip_is_public($ip), "$ip should be treated as public");
    }

    /** @return array<string, array{string}> */
    public static function privateIpProvider(): array
    {
        return [
            'loopback v4' => ['127.0.0.1'],
            'rfc1918 10' => ['10.0.0.1'],
            'rfc1918 172' => ['172.16.5.4'],
            'rfc1918 192' => ['192.168.1.1'],
            'link-local v4' => ['169.254.169.254'],
            'unspecified v4' => ['0.0.0.0'],
            'loopback v6' => ['::1'],
            'unspecified v6' => ['::'],
            'unique-local v6' => ['fc00::1'],
            'unique-local v6 fd' => ['fd12:3456::1'],
            'link-local v6' => ['fe80::1'],
            'v4-mapped loopback' => ['::ffff:127.0.0.1'],
            'not an ip' => ['not-an-ip'],
        ];
    }

    /** @dataProvider privateIpProvider */
    public function testNonPublicAddressesAreRejected(string $ip): void
    {
        $this->assertFalse(gtds_ip_is_public($ip), "$ip should not be treated as public");
    }

    public function testValidatePublicLiteralUrl(): void
    {
        $result = gtds_ssrf_validate('https://8.8.8.8:8443/path');
        $this->assertSame('8.8.8.8', $result['host']);
        $this->assertSame(8443, $result['port']);
        $this->assertSame(['8.8.8.8'], $result['ips']);
    }

    public function testValidateDefaultsPortByScheme(): void
    {
        $this->assertSame(443, gtds_ssrf_validate('https://1.1.1.1/')['port']);
        $this->assertSame(80, gtds_ssrf_validate('http://1.1.1.1/')['port']);
    }

    /** @return array<string, array{string}> */
    public static function blockedUrlProvider(): array
    {
        return [
            'loopback literal' => ['http://127.0.0.1/'],
            'private literal' => ['http://10.0.0.1/admin'],
            'metadata literal' => ['http://169.254.169.254/latest/meta-data/'],
            'loopback v6 literal' => ['http://[::1]:80/'],
            'file scheme' => ['file:///etc/passwd'],
            'gopher scheme' => ['gopher://127.0.0.1:6379/'],
            'ftp scheme' => ['ftp://8.8.8.8/'],
            'no scheme' => ['//8.8.8.8/'],
            'no host' => ['http:///path'],
            'localhost name' => ['http://localhost/'],
        ];
    }

    /** @dataProvider blockedUrlProvider */
    public function testValidateRejectsUnsafeUrls(string $url): void
    {
        $this->expectException(SsrfBlockedException::class);
        gtds_ssrf_validate($url);
    }

    public function testCurlOptionsPinAllResolvedIps(): void
    {
        $options = gtds_ssrf_curl_options(['host' => 'example.test', 'port' => 443, 'ips' => ['8.8.8.8', '1.1.1.1']]);
        $this->assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $this->assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $options[CURLOPT_REDIR_PROTOCOLS]);
        $this->assertContains('example.test:443:8.8.8.8', $options[CURLOPT_RESOLVE]);
        $this->assertContains('example.test:443:1.1.1.1', $options[CURLOPT_RESOLVE]);
    }
}
