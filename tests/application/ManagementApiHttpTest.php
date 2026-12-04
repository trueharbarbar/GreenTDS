<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * End-to-end tests: a throwaway copy of the tracker is served by the PHP
 * built-in server and driven over real HTTP, exactly as an API client would.
 */
class ManagementApiHttpTest extends TestCase
{
    private const SKIPPED_PATHS = [
        'backups', 'logs', 'tmp', 'clientlogs', 'temp_update', 'caching', 'settings.local.php',
        'bases/device', 'admin/img', 'admin/css', 'admin/js', 'api/v1/config.local.php',
    ];

    private static string $root = '';
    private static string $baseUrl = '';
    private static string $adminToken = '';
    private static string $readOnlyToken = '';
    /** @var resource|null */
    private static $process = null;
    /** @var array<int, resource> */
    private static array $pipes = [];

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('sqlite3')) {
            self::markTestSkipped('sqlite3 extension is required');
        }
        self::$root = sys_get_temp_dir() . '/gtds-mgmt-http-' . bin2hex(random_bytes(6));
        self::copyTree(realpath(__DIR__ . '/../../code'), self::$root, '');
        foreach (['tmp', 'logs', 'caching/landings', 'caching/whites', 'caching/runtime'] as $directory) {
            mkdir(self::$root . '/' . $directory, 0777, true);
        }
        file_put_contents(
            self::$root . '/api/v1/config.local.php',
            "<?php return ['rateLimit' => ['requestsPerMinute' => 100000, 'authFailures' => 8, 'authFailureWindow' => 300]];"
        );

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            self::markTestSkipped("Cannot allocate local port: {$error}");
        }
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::$baseUrl = "http://127.0.0.1:{$port}/api/v1";

        self::$process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:{$port}", __DIR__ . '/management_api_router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            self::$pipes,
            self::$root,
            ['GTDS_TEST_ROOT' => self::$root, 'PATH' => (string)getenv('PATH')]
        );
        if (!is_resource(self::$process)) {
            self::markTestSkipped('Cannot start local PHP server');
        }
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
            if (is_resource($connection)) {
                fclose($connection);
                return;
            }
            usleep(50000);
        }
        self::markTestSkipped('Local PHP server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$process)) {
            proc_terminate(self::$process);
            proc_close(self::$process);
        }
        if (self::$root !== '' && is_dir(self::$root)) {
            self::removeTree(self::$root);
        }
    }

    public function testApiIsInvisibleUntilTheFirstTokenIsIssued(): void
    {
        $response = $this->call('GET', '/ping', null, 'gtds_000000000000_' . str_repeat('A', 43));
        $this->assertSame(404, $response['status']);
        $this->assertSame('Not Found', $response['body']);
        $this->assertFileDoesNotExist(self::$root . '/tmp/mgmtapi.db', 'web requests never create the token store');

        self::$adminToken = $this->issueToken('Admin', '*');
        self::$readOnlyToken = $this->issueToken('Reader', 'stats:read,campaigns:read');

        $response = $this->call('GET', '/ping', null, self::$adminToken);
        $this->assertSame(200, $response['status']);
        $this->assertSame('ok', $response['json']['data']['status']);
    }

    public function testRequestsWithoutAValidBearerTokenAreRejected(): void
    {
        $missing = $this->call('GET', '/campaigns');
        $this->assertSame(401, $missing['status']);
        $this->assertStringContainsString('Bearer', $missing['headers']['www-authenticate'] ?? '');
        $this->assertSame('unauthorized', $missing['json']['error']['code']);
        $this->assertNotEmpty($missing['json']['requestId']);

        $wrong = substr(self::$adminToken, 0, -1) . (self::$adminToken[-1] === 'A' ? 'B' : 'A');
        $this->assertSame(401, $this->call('GET', '/campaigns', null, $wrong)['status']);
        $this->assertSame(401, $this->call('GET', '/campaigns?token=' . self::$adminToken)['status'], 'tokens are never read from the URL');
    }

    public function testResponsesCarryHardeningHeadersAndAreNeverCached(): void
    {
        $response = $this->call('GET', '/auth/token', null, self::$adminToken);
        $this->assertSame(200, $response['status']);
        $this->assertSame('no-store', $response['headers']['cache-control']);
        $this->assertSame('nosniff', $response['headers']['x-content-type-options']);
        $this->assertSame('DENY', $response['headers']['x-frame-options']);
        $this->assertStringStartsWith('application/json', $response['headers']['content-type']);
        $this->assertArrayHasKey('x-request-id', $response['headers']);
        $this->assertArrayHasKey('ratelimit-remaining', $response['headers']);
        $this->assertArrayNotHasKey('x-powered-by', $response['headers']);
        $this->assertSame(['*'], $response['json']['data']['scopes']);
    }

    public function testCampaignLifecycle(): void
    {
        $created = $this->call('POST', '/campaigns', ['name' => 'Summer sale'], self::$adminToken);
        $this->assertSame(201, $created['status']);
        $id = $created['json']['data']['id'];
        $this->assertStringEndsWith("/campaigns/{$id}", $created['headers']['location']);
        $this->assertSame('Summer sale', $created['json']['data']['name']);

        $patched = $this->call('PATCH', "/campaigns/{$id}", [
            'name' => 'Summer sale v2',
            'settings' => [
                'domains' => ['Shop.Example.com'],
                'uniqueness' => ['enabled' => true, 'ttl_hours' => 48],
                'black' => ['flows' => [[
                    'name' => 'Main',
                    'filters' => [],
                    'distribution' => 'weighted',
                    'steps' => [[
                        'action' => 'redirect',
                        'redirect' => ['type' => 307, 'urls' => [
                            ['url' => 'https://offer.example/a', 'weight' => 3],
                            ['url' => 'https://offer.example/b', 'weight' => 1],
                        ]],
                    ]],
                ]]],
            ],
        ], self::$adminToken);
        $this->assertSame(200, $patched['status'], $patched['body']);
        $settings = $patched['json']['data']['settings'];
        $this->assertSame('Summer sale v2', $patched['json']['data']['name']);
        $this->assertSame(['shop.example.com'], $settings['domains']);
        $this->assertSame(48, $settings['uniqueness']['ttl_hours']);
        $this->assertSame('cookie_ip_ua', $settings['uniqueness']['method'], 'fields missing from a patch keep their value');
        $this->assertSame([75, 25], array_column($settings['black']['flows'][0]['steps'][0]['redirect']['urls'], 'weight'));

        foreach ([
            ['settings' => ['uniqueness' => ['ttl_hours' => 99999]]],
            ['settings' => ['no_such_section' => true]],
            ['settings' => ['white' => 'not an object']],
            ['settings' => ['statistics' => ['tables' => []]]],
            ['settings' => ['black' => ['flows' => [['name' => 'X', 'filters' => [], 'steps' => [['action' => 'folder', 'folders' => [['name' => 'not-uploaded', 'weight' => 100]]]]]]]]],
            ['settings' => ['white' => ['action' => 'folder', 'folders' => ['not-uploaded']]]],
            ['settings' => ['black' => ['flows' => [['name' => 'X', 'steps' => [['action' => 'redirect', 'redirect' => ['urls' => [['url' => 'nope']]]]]]]]]],
            ['name' => ''],
            [],
        ] as $index => $invalid) {
            $response = $this->call('PATCH', "/campaigns/{$id}", $invalid, self::$adminToken);
            $this->assertSame(422, $response['status'], "invalid patch #{$index}: " . $response['body']);
        }
        $unchanged = $this->call('GET', "/campaigns/{$id}", null, self::$adminToken);
        $this->assertSame($settings, $unchanged['json']['data']['settings'], 'rejected patches change nothing');

        $clash = $this->call('POST', '/campaigns', ['name' => 'Clash', 'settings' => ['domains' => ['shop.example.com']]], self::$adminToken);
        $this->assertSame(422, $clash['status']);
        $this->assertSame('domain_rejected', $clash['json']['error']['code']);
        $names = array_column($this->call('GET', '/campaigns', null, self::$adminToken)['json']['data'], 'name');
        $this->assertNotContains('Clash', $names, 'a campaign that fails validation is not left behind');

        $clone = $this->call('POST', "/campaigns/{$id}/clone", ['name' => 'Copy'], self::$adminToken);
        $this->assertSame(201, $clone['status']);
        $this->assertSame([], $clone['json']['data']['settings']['domains']);
        $this->assertNotSame($settings['apikey'], $clone['json']['data']['settings']['apikey'], 'a clone gets its own API key');

        $cloneId = $clone['json']['data']['id'];
        $this->assertSame(204, $this->call('DELETE', "/campaigns/{$cloneId}", null, self::$adminToken)['status']);
        $this->assertSame(404, $this->call('GET', "/campaigns/{$cloneId}", null, self::$adminToken)['status']);
        $this->assertSame(404, $this->call('DELETE', "/campaigns/{$cloneId}", null, self::$adminToken)['status']);
        $this->assertSame(405, $this->call('PUT', "/campaigns/{$id}", ['name' => 'x'], self::$adminToken)['status']);
    }

    public function testConversionStatusCatalogCanBeManagedOverTheApi(): void
    {
        $id = $this->call('POST', '/campaigns', ['name' => 'Statuses'], self::$adminToken)['json']['data']['id'];
        $base = "/campaigns/{$id}/conversion-statuses";

        $list = $this->call('GET', $base, null, self::$adminToken);
        $this->assertSame(200, $list['status'], $list['body']);
        $this->assertSame(['Lead', 'Purchase', 'Reject', 'Trash'], array_column($list['json']['data'], 'name'));
        $this->assertTrue($list['json']['data'][0]['builtIn']);

        $dep = $this->call('POST', $base, ['name' => 'Dep', 'aliases' => ['dep', 'deposit']], self::$adminToken);
        $this->assertSame(201, $dep['status'], $dep['body']);
        $this->assertSame(['name' => 'Dep', 'aliases' => ['dep', 'deposit'], 'builtIn' => false, 'repeat' => null, 'per_click' => 'paid_repeats', 'revenue' => true, 'sets_click_status' => true], $dep['json']['data']);
        $this->assertStringEndsWith("{$base}/Dep", $dep['headers']['location']);

        $dep2 = $this->call('POST', $base, ['name' => 'Dep2', 'repeat' => ['of' => 'dep', 'number' => 2]], self::$adminToken);
        $this->assertSame(201, $dep2['status'], $dep2['body']);
        $this->assertSame(['of' => 'Dep', 'number' => 2, 'and_later' => false], $dep2['json']['data']['repeat']);
        $dep3 = $this->call('POST', $base, ['name' => 'Dep3Plus', 'aliases' => 'dep3', 'repeat' => ['of' => 'Dep', 'number' => 3, 'and_later' => true]], self::$adminToken);
        $this->assertSame(201, $dep3['status'], $dep3['body']);
        $attempt = $this->call('POST', $base, ['name' => 'DepAttempt', 'aliases' => ['dep_attempt'], 'per_click' => 'unlimited', 'revenue' => false, 'sets_click_status' => false], self::$adminToken);
        $this->assertSame(201, $attempt['status'], $attempt['body']);
        $this->assertSame('unlimited', $attempt['json']['data']['per_click']);
        $this->assertFalse($attempt['json']['data']['revenue']);
        $this->assertFalse($attempt['json']['data']['sets_click_status']);
        $this->assertSame(422, $this->call('PATCH', "{$base}/DepAttempt", ['revenue' => 'maybe'], self::$adminToken)['status']);

        foreach ([
            [['name' => 'Dep'], 409],
            [['name' => 'lead'], 409],
            [['name' => 'X', 'aliases' => ['deposit']], 422],
            [['name' => 'X', 'repeat' => ['of' => 'Nope', 'number' => 2]], 422],
            [['name' => 'X', 'repeat' => ['of' => 'Dep', 'number' => 1]], 422],
            [['name' => 'X', 'repeat' => ['of' => 'Dep', 'number' => 2]], 422],
            [['name' => 'X', 'repeat' => ['of' => 'Dep2', 'number' => 3]], 422],
            [['name' => 'X', 'extra' => true], 422],
            [['name' => '1bad'], 422],
            [['name' => 'X', 'per_click' => 'twice'], 422],
        ] as $index => [$body, $expected]) {
            $response = $this->call('POST', $base, $body, self::$adminToken);
            $this->assertSame($expected, $response['status'], "invalid create #{$index}: " . $response['body']);
        }

        $patched = $this->call('PATCH', "{$base}/dep2", ['aliases' => ['redep'], 'repeat' => ['of' => 'Dep', 'number' => 2, 'and_later' => false]], self::$adminToken);
        $this->assertSame(200, $patched['status'], $patched['body']);
        $this->assertSame(['redep'], $patched['json']['data']['aliases']);
        $cleared = $this->call('PATCH', "{$base}/DepAttempt", ['repeat' => null], self::$adminToken);
        $this->assertSame(200, $cleared['status'], $cleared['body']);
        $this->assertNull($cleared['json']['data']['repeat']);
        $once = $this->call('PATCH', "{$base}/Lead", ['per_click' => 'once'], self::$adminToken);
        $this->assertSame(200, $once['status'], $once['body']);
        $this->assertSame('once', $once['json']['data']['per_click']);
        $this->assertSame(404, $this->call('PATCH', "{$base}/Nope", ['aliases' => []], self::$adminToken)['status']);
        $this->assertSame(422, $this->call('PATCH', "{$base}/Dep2", ['name' => 'Other'], self::$adminToken)['status']);
        $this->assertSame(422, $this->call('PATCH', "{$base}/Lead", ['repeat' => ['of' => 'Dep', 'number' => 5]], self::$adminToken)['status']);

        $guide = $this->call('GET', "/campaigns/{$id}/postback-guide", null, self::$readOnlyToken);
        $this->assertSame(200, $guide['status'], $guide['body']);
        $guide = $guide['json']['data'];
        $this->assertStringContainsString('/api/postback.php?clickid={clickid_macro}&status={status_macro}', $guide['postbackUrl']);
        $byName = array_column($guide['statuses'], null, 'name');
        $this->assertStringContainsString('status=dep&', $byName['Dep']['exampleUrl']);
        $this->assertNull($byName['Dep2']['exampleUrl'], 'repeat statuses are assigned, never sent');
        $this->assertStringContainsString('Keep sending the Dep status', $byName['Dep2']['note']);
        $this->assertSame('unlimited', $byName['DepAttempt']['per_click']);
        $this->assertContains('unknown_status', array_column($guide['responses'], 'code'));
        $this->assertSame(['/fund'], array_map(static fn(array $short): string => (string)parse_url($short['url'], PHP_URL_PATH), $guide['shortUrls']), 'only dep exists here, so only /fund is offered');

        $settings = $this->call('GET', "/campaigns/{$id}", null, self::$adminToken)['json']['data']['settings'];
        $names = array_column($settings['conversions']['statuses'], 'name');
        $this->assertSame(['Lead', 'Purchase', 'Reject', 'Trash', 'Dep', 'Dep2', 'Dep3Plus', 'DepAttempt'], $names);

        $this->assertSame(422, $this->call('DELETE', "{$base}/Lead", null, self::$adminToken)['status']);
        $blocked = $this->call('DELETE', "{$base}/Dep", null, self::$adminToken);
        $this->assertSame(422, $blocked['status']);
        $this->assertSame(['Dep2', 'Dep3Plus'], $blocked['json']['error']['details']['statuses']);
        $this->assertSame(204, $this->call('DELETE', "{$base}/" . 'Dep3Plus', null, self::$adminToken)['status']);
        $this->assertSame(204, $this->call('DELETE', "{$base}/Dep2", null, self::$adminToken)['status']);
        $this->assertSame(204, $this->call('DELETE', "{$base}/Dep", null, self::$adminToken)['status']);
        $this->assertSame(404, $this->call('DELETE', "{$base}/Dep", null, self::$adminToken)['status']);
        $this->assertSame(403, $this->call('POST', $base, ['name' => 'RO'], self::$readOnlyToken)['status']);
        $this->assertSame(200, $this->call('GET', $base, null, self::$readOnlyToken)['status']);
        $this->assertSame(204, $this->call('DELETE', "/campaigns/{$id}", null, self::$adminToken)['status']);
    }

    public function testTokenIsLimitedToItsScopesAndRefusedWritesAreAudited(): void
    {
        $this->assertSame(200, $this->call('GET', '/campaigns', null, self::$readOnlyToken)['status']);

        $refused = $this->call('POST', '/campaigns', ['name' => 'Should not exist'], self::$readOnlyToken);
        $this->assertSame(403, $refused['status']);
        $this->assertSame('insufficient_scope', $refused['json']['error']['code']);
        $this->assertSame('campaigns:write', $refused['json']['error']['details']['requiredScope']);
        foreach (['/settings/system', '/files/landings', '/system/audit', '/system/backups'] as $path) {
            $this->assertSame(403, $this->call('GET', $path, null, self::$readOnlyToken)['status'], $path);
        }

        $audit = $this->call('GET', '/system/audit?limit=50', null, self::$adminToken)['json']['data'];
        $refusedEntries = array_filter(
            $audit,
            static fn(array $entry): bool => $entry['status'] === 403 && $entry['method'] === 'POST' && $entry['path'] === '/campaigns'
        );
        $this->assertCount(1, $refusedEntries);
        $this->assertStringNotContainsString('gtds_', json_encode($audit), 'the audit trail never contains tokens');
    }

    public function testStatisticsAndClickLogsHonourFilters(): void
    {
        $campaignId = $this->call('POST', '/campaigns', ['name' => 'Stats'], self::$adminToken)['json']['data']['id'];
        $database = new SQLite3(self::$root . '/db/clicks.db');
        $base = strtotime('2026-11-28 12:00:00 UTC');
        foreach ([['US', 'fb'], ['US', 'tt'], ['DE', 'fb'], ['DE', 'fb'], ['BR', 'tt']] as $index => [$country, $source]) {
            $statement = $database->prepare(
                "INSERT INTO clicks (campaign_id, time, ip, country, lang, os, device, userid, clickid, flow, params, cost)
                 VALUES (:campaign, :time, '198.51.100.1', :country, 'en', 'Android', 'mobile', :user, :click, 'Main', :params, 0.1)"
            );
            $statement->bindValue(':campaign', $campaignId, SQLITE3_INTEGER);
            $statement->bindValue(':time', $base + $index, SQLITE3_INTEGER);
            $statement->bindValue(':country', $country);
            $statement->bindValue(':user', 'user' . $index);
            $statement->bindValue(':click', 'apitest' . $index);
            $statement->bindValue(':params', json_encode(['utm_source' => $source]));
            $statement->execute();
        }
        $database->close();
        $period = ['from' => '2026-11-28', 'to' => '2026-11-28', 'timezone' => 'UTC'];

        $report = $this->call('POST', "/campaigns/{$campaignId}/statistics/query", $period + [
            'columns' => ['clicks', 'costs'],
            'groupBy' => ['country'],
            'filters' => ['rules' => [['field' => 'param.utm_source', 'operator' => '=', 'value' => 'fb']]],
            'orderBy' => [['field' => 'clicks', 'dir' => 'desc']],
        ], self::$readOnlyToken);
        $this->assertSame(200, $report['status'], $report['body']);
        $this->assertSame(['DE' => 2, 'US' => 1], array_column($report['json']['data']['rows'], 'clicks', 'group'));
        $this->assertSame(3, $report['json']['data']['totals']['clicks']);

        foreach ([
            ['columns' => ['clicks'], 'filters' => ['rules' => [['field' => 'ip', 'operator' => '=', 'value' => '1']]]],
            ['columns' => ['clicks'], 'filters' => ['rules' => [['field' => "param.x') OR 1=1--", 'operator' => '=', 'value' => '1']]]],
            ['columns' => ['clicks; DROP TABLE clicks']],
            ['columns' => ['clicks'], 'groupBy' => ['ua']],
            ['columns' => []],
        ] as $index => $invalid) {
            $response = $this->call('POST', "/campaigns/{$campaignId}/statistics/query", $period + $invalid, self::$readOnlyToken);
            $this->assertSame(422, $response['status'], "invalid report #{$index}");
        }

        $injection = $this->call('POST', "/campaigns/{$campaignId}/statistics/query", $period + [
            'columns' => ['clicks'],
            'filters' => ['rules' => [['field' => 'country', 'operator' => '=', 'value' => "US' OR '1'='1"]]],
        ], self::$readOnlyToken);
        $this->assertSame(200, $injection['status']);
        $this->assertEmpty($injection['json']['data']['totals']['clicks'], 'a filter value is data, never SQL');

        $query = http_build_query($period + [
            'size' => 2,
            'sort' => 'time',
            'dir' => 'asc',
            'filters' => json_encode(['rules' => [['field' => 'country', 'operator' => 'in', 'value' => ['DE', 'BR']]]]),
        ]);
        $clicks = $this->call('GET', "/campaigns/{$campaignId}/clicks?{$query}", null, self::$readOnlyToken);
        $this->assertSame(200, $clicks['status'], $clicks['body']);
        $this->assertSame(['apitest2', 'apitest3'], array_column($clicks['json']['data'], 'clickid'));
        $this->assertSame(2, $clicks['json']['meta']['lastPage']);
        $this->assertSame(422, $this->call('GET', "/campaigns/{$campaignId}/clicks?sort=password", null, self::$readOnlyToken)['status']);
        $this->assertSame(200, $this->call('GET', '/clicks/apitest0', null, self::$readOnlyToken)['status']);
        $this->assertSame(404, $this->call('GET', '/clicks/unknown', null, self::$readOnlyToken)['status']);

        $dashboard = $this->call('GET', '/statistics/campaigns?' . http_build_query($period + ['columns' => 'clicks']), null, self::$readOnlyToken);
        $this->assertSame(5, array_column($dashboard['json']['data'], 'clicks', 'id')[$campaignId]);
    }

    public function testFileEndpointsStayInsideTheLandingFolder(): void
    {
        mkdir(self::$root . '/caching/landings/promo/css', 0777, true);
        file_put_contents(self::$root . '/caching/landings/promo/index.html', '<h1>hi</h1>');

        $this->assertSame(['promo'], $this->call('GET', '/files/landings', null, self::$adminToken)['json']['data']);
        $read = $this->call('GET', '/files/landings/promo/file?path=index.html', null, self::$adminToken);
        $this->assertSame('<h1>hi</h1>', $read['json']['data']['content']);

        $written = $this->call('PUT', '/files/landings/promo/file?path=js/app.js', ['content' => 'console.log(1)'], self::$adminToken);
        $this->assertSame(201, $written['status']);
        $this->assertSame('console.log(1)', file_get_contents(self::$root . '/caching/landings/promo/js/app.js'));

        foreach ([
            'path=' . rawurlencode('../../../settings.php'),
            'path=' . rawurlencode('/etc/passwd'),
            'path=' . rawurlencode('css/../../../db/clicks.db'),
            'path=' . rawurlencode('.htaccess'),
            'path=' . rawurlencode('..\\..\\settings.php'),
        ] as $query) {
            $this->assertSame(422, $this->call('GET', "/files/landings/promo/file?{$query}", null, self::$adminToken)['status'], $query);
            $this->assertSame(422, $this->call('PUT', "/files/landings/promo/file?{$query}", ['content' => 'x'], self::$adminToken)['status'], $query);
        }
        $this->assertContains($this->call('GET', '/files/landings/..%2F..%2Fdb', null, self::$adminToken)['status'], [400, 404]);
        $this->assertSame(404, $this->call('GET', '/files/secrets', null, self::$adminToken)['status']);

        symlink(self::$root . '/db', self::$root . '/caching/landings/promo/leak');
        $this->assertSame(403, $this->call('GET', '/files/landings/promo/file?path=leak/clicks.db', null, self::$adminToken)['status']);
        $this->assertSame(403, $this->call('PUT', '/files/landings/promo/file?path=leak/x.php', ['content' => 'x'], self::$adminToken)['status']);
        $this->assertFileDoesNotExist(self::$root . '/db/x.php');
    }

    public function testRepeatedFailuresLockOutTheAddressButNeverAValidToken(): void
    {
        $garbage = 'gtds_000000000000_' . str_repeat('B', 43);
        $statuses = [];
        for ($attempt = 0; $attempt < 12; $attempt++) {
            $statuses[] = $this->call('GET', '/ping', null, $garbage)['status'];
        }
        $this->assertContains(401, $statuses);
        $this->assertSame(429, end($statuses));

        $locked = $this->call('GET', '/ping', null, $garbage);
        $this->assertGreaterThan(0, (int)$locked['headers']['retry-after']);
        $this->assertSame(200, $this->call('GET', '/ping', null, self::$adminToken)['status']);
    }

    private function issueToken(string $name, string $scopes): string
    {
        $output = [];
        $exitCode = 1;
        exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::$root . '/api/v1/bin/token.php')
            . ' create --name=' . escapeshellarg($name) . ' --scopes=' . escapeshellarg($scopes) . ' 2>&1',
            $output,
            $exitCode
        );
        $this->assertSame(0, $exitCode, implode("\n", $output));
        $this->assertSame(1, preg_match('/gtds_[a-f0-9]{12}_[A-Za-z0-9_-]{43}/', implode("\n", $output), $matches));
        return $matches[0];
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array{status: int, headers: array<string, string>, body: string, json: array<string, mixed>}
     */
    private function call(string $method, string $path, ?array $body = null, ?string $token = null): array
    {
        $headers = ['Connection: close'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $options = ['method' => $method, 'ignore_errors' => true, 'timeout' => 30];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options['content'] = json_encode($body, JSON_THROW_ON_ERROR);
        }
        $options['header'] = implode("\r\n", $headers);

        $raw = file_get_contents(self::$baseUrl . $path, false, stream_context_create(['http' => $options]));
        $responseHeaders = [];
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $matches) === 1) {
                $status = (int)$matches[1];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
        }
        $decoded = json_decode((string)$raw, true);
        return ['status' => $status, 'headers' => $responseHeaders, 'body' => (string)$raw, 'json' => is_array($decoded) ? $decoded : []];
    }

    private static function copyTree(string $source, string $destination, string $relative): void
    {
        mkdir($destination, 0777, true);
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $entryRelative = ltrim($relative . '/' . $entry, '/');
            if (in_array($entryRelative, self::SKIPPED_PATHS, true) || preg_match('#\.(db|db-wal|db-shm|mmdb)$#', $entry) === 1) {
                continue;
            }
            $from = $source . '/' . $entry;
            if (is_dir($from) && !is_link($from)) {
                self::copyTree($from, $destination . '/' . $entry, $entryRelative);
            } elseif (is_file($from) && is_readable($from)) {
                copy($from, $destination . '/' . $entry);
            }
        }
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
