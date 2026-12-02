<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use GreenTds\ManagementApi\Config;
use GreenTds\ManagementApi\Security\AuditLog;
use GreenTds\ManagementApi\Security\IpUtils;
use GreenTds\ManagementApi\Security\RateLimiter;
use GreenTds\ManagementApi\Security\Scopes;
use GreenTds\ManagementApi\Security\Storage;
use GreenTds\ManagementApi\Security\TokenStore;

require_once __DIR__ . '/../../code/api/v1/src/bootstrap.php';

/**
 * Tokens, permissions, client address resolution, rate limiting and the audit trail.
 */
class ManagementApiSecurityTest extends TestCase
{
    private string $directory;
    private Storage $storage;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/gtds-mgmt-security-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/tmp', 0777, true);
        $this->storage = new Storage(Storage::pathFor($this->directory));
        $this->storage->initialize();
    }

    protected function tearDown(): void
    {
        unset($this->storage);
        gc_collect_cycles();
        @unlink($this->directory . '/tmp/' . Storage::FILE_NAME);
        @rmdir($this->directory . '/tmp');
        @rmdir($this->directory);
    }

    public function testStorageLivesInTheRuntimeDirectorySkippedByBackups(): void
    {
        $this->assertSame($this->directory . '/tmp/mgmtapi.db', $this->storage->path());
        $this->assertTrue($this->storage->exists());
    }

    public function testCreatedTokenAuthenticatesAndOnlyItsHashIsStored(): void
    {
        $tokens = new TokenStore($this->storage);
        $created = $tokens->create('Reporting', [Scopes::STATS_READ]);

        $this->assertMatchesRegularExpression(TokenStore::TOKEN_PATTERN, $created['token']);
        $secret = substr($created['token'], strlen('gtds_' . $created['id'] . '_'));
        $this->assertStringNotContainsString($secret, (string)file_get_contents($this->storage->path()));

        $result = $tokens->verify($created['token'], '203.0.113.7');
        $this->assertSame('ok', $result['status']);
        $this->assertSame($created['id'], $result['principal']->tokenId);
        $this->assertSame([Scopes::STATS_READ], $result['principal']->scopes);
        $this->assertSame('203.0.113.7', $result['principal']->ip);
    }

    public function testWrongSecretUnknownIdAndMalformedTokensAreRejected(): void
    {
        $tokens = new TokenStore($this->storage);
        $created = $tokens->create('Bot', [Scopes::STATS_READ]);
        $wrongSecret = substr($created['token'], 0, -1) . ($created['token'][-1] === 'A' ? 'B' : 'A');

        $this->assertSame('invalid', $tokens->verify($wrongSecret, '203.0.113.7')['status']);
        $this->assertSame('invalid', $tokens->verify('gtds_000000000000_' . str_repeat('A', 43), '203.0.113.7')['status']);
        $this->assertSame('invalid', $tokens->verify('', '203.0.113.7')['status']);
        $this->assertSame('invalid', $tokens->verify("gtds_' OR 1=1 --", '203.0.113.7')['status']);
        $this->assertSame('invalid', $tokens->verify(strtoupper($created['token']), '203.0.113.7')['status']);
    }

    public function testRevokedAndExpiredTokensStopWorking(): void
    {
        $tokens = new TokenStore($this->storage);
        $now = 1_800_000_000;

        $expiring = $tokens->create('Short lived', [Scopes::STATS_READ], [], $now + 60, $now);
        $this->assertSame('ok', $tokens->verify($expiring['token'], '203.0.113.7', $now + 59)['status']);
        $this->assertSame('invalid', $tokens->verify($expiring['token'], '203.0.113.7', $now + 60)['status']);

        $revocable = $tokens->create('Revocable', [Scopes::ALL], [], null, $now);
        $this->assertTrue($tokens->revoke($revocable['id'], $now + 1));
        $this->assertFalse($tokens->revoke($revocable['id'], $now + 2), 'revoking twice reports nothing changed');
        $this->assertSame('invalid', $tokens->verify($revocable['token'], '203.0.113.7', $now + 3)['status']);
        $this->assertFalse($tokens->hasUsableTokens($now + 61), 'no usable token left once both are dead');
    }

    public function testTokenBoundToAddressesIsRefusedElsewhere(): void
    {
        $tokens = new TokenStore($this->storage);
        $created = $tokens->create('Office only', [Scopes::ALL], ['198.51.100.0/24', '2001:db8::/32']);

        $this->assertSame('ok', $tokens->verify($created['token'], '198.51.100.20')['status']);
        $this->assertSame('ok', $tokens->verify($created['token'], '2001:db8::1')['status']);
        $this->assertSame('ip_not_allowed', $tokens->verify($created['token'], '198.51.101.20')['status']);
        $this->assertSame('ip_not_allowed', $tokens->verify($created['token'], '2001:db9::1')['status']);
    }

    public function testCreateValidatesItsInput(): void
    {
        $tokens = new TokenStore($this->storage);
        foreach ([
            ['', [Scopes::STATS_READ], [], null],
            ['Name', [], [], null],
            ['Name', ['stats:everything'], [], null],
            ['Name', [Scopes::STATS_READ], ['not-an-ip'], null],
            ['Name', [Scopes::STATS_READ], ['10.0.0.0/33'], null],
            ['Name', [Scopes::STATS_READ], [], time() - 1],
        ] as [$name, $scopes, $ips, $expires]) {
            try {
                $tokens->create($name, $scopes, $ips, $expires);
                $this->fail('Expected create() to reject its arguments');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $tokens->all());
    }

    public function testListingNeverExposesSecretsOrHashes(): void
    {
        $tokens = new TokenStore($this->storage);
        $tokens->create('Listed', [Scopes::STATS_READ], ['10.0.0.1']);
        $listed = $tokens->all();

        $this->assertCount(1, $listed);
        $this->assertArrayNotHasKey('secret_hash', $listed[0]);
        $this->assertSame(['10.0.0.1'], $listed[0]['allowed_ips']);
    }

    public function testWriteScopeImpliesReadOfTheSameAreaOnly(): void
    {
        $this->assertTrue(Scopes::allows([Scopes::CAMPAIGNS_WRITE], Scopes::CAMPAIGNS_READ));
        $this->assertTrue(Scopes::allows([Scopes::ALL], Scopes::SYSTEM_WRITE));
        $this->assertFalse(Scopes::allows([Scopes::CAMPAIGNS_READ], Scopes::CAMPAIGNS_WRITE));
        $this->assertFalse(Scopes::allows([Scopes::CAMPAIGNS_WRITE], Scopes::STATS_READ));
        $this->assertFalse(Scopes::allows([Scopes::FILES_READ, Scopes::STATS_READ], Scopes::SYSTEM_READ));
        $this->assertFalse(Scopes::allows([], Scopes::STATS_READ));
        $this->assertSame(['bogus'], Scopes::unknown([Scopes::STATS_READ, 'bogus']));
    }

    public function testCidrMatching(): void
    {
        $this->assertTrue(IpUtils::matches('10.1.2.3', '10.0.0.0/8'));
        $this->assertTrue(IpUtils::matches('192.168.1.130', '192.168.1.128/25'));
        $this->assertFalse(IpUtils::matches('192.168.1.127', '192.168.1.128/25'));
        $this->assertTrue(IpUtils::matches('203.0.113.7', '203.0.113.7'));
        $this->assertTrue(IpUtils::matches('8.8.8.8', '0.0.0.0/0'));
        $this->assertTrue(IpUtils::matches('2001:db8:abcd::1', '2001:db8:abcd::/48'));
        $this->assertFalse(IpUtils::matches('2001:db8:abce::1', '2001:db8:abcd::/48'));
        $this->assertFalse(IpUtils::matches('10.0.0.1', '::/0'), 'address families never match each other');
        $this->assertFalse(IpUtils::matches('garbage', '10.0.0.0/8'));
        $this->assertFalse(IpUtils::isValidRange('10.0.0.0/33'));
        $this->assertFalse(IpUtils::isValidRange('10.0.0.0/-1'));
        $this->assertTrue(IpUtils::isPrivate('127.0.0.1'));
        $this->assertTrue(IpUtils::isPrivate('172.18.0.1'));
        $this->assertFalse(IpUtils::isPrivate('8.8.8.8'));
    }

    public function testForwardingHeadersAreIgnoredUnlessThePeerIsATrustedProxy(): void
    {
        $this->assertSame('198.51.100.9', IpUtils::resolveClient('198.51.100.9', '8.8.8.8', '1.1.1.1', []));
        $this->assertSame('198.51.100.9', IpUtils::resolveClient('198.51.100.9', '8.8.8.8', '1.1.1.1', ['172.18.0.0/16']));
        $this->assertSame('8.8.8.8', IpUtils::resolveClient('172.18.0.1', '8.8.8.8', '1.1.1.1', ['172.18.0.0/16']));
        $this->assertSame('', IpUtils::resolveClient('not-an-ip', '8.8.8.8', null, []));
    }

    public function testForwardedForIsReadFromTheRightStoppingAtTheFirstForeignHop(): void
    {
        $trusted = ['172.18.0.0/16', '10.0.0.5'];
        // The left-most entries are client-controlled and must not win.
        $this->assertSame('9.9.9.9', IpUtils::resolveClient('172.18.0.1', null, '6.6.6.6, 9.9.9.9, 10.0.0.5', $trusted));
        $this->assertSame('172.18.0.1', IpUtils::resolveClient('172.18.0.1', null, null, $trusted));
        $this->assertSame('172.18.0.1', IpUtils::resolveClient('172.18.0.1', 'garbage', 'also garbage', $trusted));
    }

    public function testRateLimiterAllowsUpToTheLimitThenBlocksUntilTheWindowEnds(): void
    {
        $limiter = new RateLimiter($this->storage);
        $now = 1_800_000_000;

        for ($hit = 1; $hit <= 3; $hit++) {
            $state = $limiter->hit('token:abc', 3, 60, $now);
            $this->assertTrue($state['allowed']);
            $this->assertSame(3 - $hit, $state['remaining']);
        }
        $blocked = $limiter->hit('token:abc', 3, 60, $now + 10);
        $this->assertFalse($blocked['allowed']);
        $this->assertSame($now + 60, $blocked['resetAt']);
        $this->assertSame(50, $limiter->retryAfter('token:abc', 3, 60, $now + 10));

        $this->assertTrue($limiter->hit('token:other', 3, 60, $now + 10)['allowed'], 'buckets are independent');
        $this->assertTrue($limiter->hit('token:abc', 3, 60, $now + 60)['allowed'], 'a new window starts clean');
        $this->assertSame(0, $limiter->retryAfter('token:abc', 3, 60, $now + 61));
    }

    public function testRateLimiterResetAndPrune(): void
    {
        $limiter = new RateLimiter($this->storage);
        $now = 1_800_000_000;
        $limiter->hit('authfail:1.2.3.4', 1, 300, $now);
        $this->assertGreaterThan(0, $limiter->retryAfter('authfail:1.2.3.4', 1, 300, $now + 1));

        $limiter->reset('authfail:1.2.3.4');
        $this->assertSame(0, $limiter->retryAfter('authfail:1.2.3.4', 1, 300, $now + 1));

        $limiter->hit('old', 5, 60, $now - 200000);
        $limiter->prune(86400, $now);
        $this->assertSame([], $this->storage->select("SELECT bucket FROM rate_limits WHERE bucket = 'old'"));
    }

    public function testAuditLogPagesNewestFirstAndPrunes(): void
    {
        $audit = new AuditLog($this->storage);
        $now = 1_800_000_000;
        $audit->record('r1', 'tok1', '203.0.113.7', 'POST', '/campaigns', 201, null, $now - 100 * 86400);
        $audit->record('r2', 'tok1', '203.0.113.7', 'DELETE', '/campaigns/5', 204, null, $now - 10);
        $audit->record('r3', null, '198.51.100.1', 'GET', '/ping', 401, 'token rejected: invalid', $now - 5);

        $firstPage = $audit->page(2);
        $this->assertSame(['r3', 'r2'], array_column($firstPage['entries'], 'request_id'));
        $this->assertNotNull($firstPage['nextBefore']);
        $secondPage = $audit->page(2, $firstPage['nextBefore']);
        $this->assertSame(['r1'], array_column($secondPage['entries'], 'request_id'));
        $this->assertNull($secondPage['nextBefore']);

        $this->assertSame(['r2', 'r1'], array_column($audit->page(10, null, 'tok1')['entries'], 'request_id'));

        $audit->prune(90, $now);
        $this->assertSame(['r3', 'r2'], array_column($audit->page(10)['entries'], 'request_id'));
    }

    public function testLocalConfigOverridesOnlyKnownKeys(): void
    {
        $moduleDir = $this->directory . '/module';
        mkdir($moduleDir);
        copy(__DIR__ . '/../../code/api/v1/config.php', $moduleDir . '/config.php');
        file_put_contents(
            $moduleDir . '/config.local.php',
            "<?php return ['rateLimit' => ['requestsPerMinute' => 7, 'bogus' => 1], 'trustedProxies' => ['10.0.0.1'], 'unknown' => true];"
        );

        try {
            $config = Config::load($moduleDir);
            $this->assertSame(7, $config->int('rateLimit.requestsPerMinute'));
            $this->assertSame(10, $config->int('rateLimit.authFailures'), 'untouched defaults survive a partial override');
            $this->assertSame(['10.0.0.1'], $config->stringList('trustedProxies'));
            $this->assertTrue($config->bool('requireHttps'));
            $this->expectException(RuntimeException::class);
            $config->get('unknown');
        } finally {
            unlink($moduleDir . '/config.php');
            unlink($moduleDir . '/config.local.php');
            rmdir($moduleDir);
        }
    }
}
