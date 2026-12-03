<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use GreenTds\ManagementApi\Http\ApiException;
use GreenTds\ManagementApi\Http\Request;
use GreenTds\ManagementApi\Http\Router;
use GreenTds\ManagementApi\Support\DateRange;
use GreenTds\ManagementApi\Support\Filters;
use GreenTds\ManagementApi\Support\Input;
use GreenTds\ManagementApi\Support\SafePath;
use GreenTds\ManagementApi\Support\ZipInstaller;

require_once __DIR__ . '/../../code/api/v1/src/bootstrap.php';

/**
 * Request parsing, routing, input validation, path confinement and archive installation.
 */
class ManagementApiSupportTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/gtds-mgmt-support-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        SafePath::deleteRecursive($this->directory);
    }

    // ── Request and routing ──

    public function testRouteIsTakenFromThePathOrFromTheFallbackQueryParameter(): void
    {
        $this->assertSame(['campaigns', '5'], Request::resolveSegments('/api/v1/campaigns/5?x=1', []));
        $this->assertSame(['campaigns', '5'], Request::resolveSegments('/tds/api/v1/campaigns/5/', []));
        $this->assertSame(['campaigns'], Request::resolveSegments('/api/v1/index.php?route=/campaigns', ['route' => '/campaigns']));
        $this->assertSame([], Request::resolveSegments('/api/v1/', []));
        $this->assertSame(['tables', 'Geo report'], Request::resolveSegments('/api/v1/tables/Geo%20report', []));
    }

    /** @return array<string, array{string}> */
    public static function hostileRoutes(): array
    {
        return [
            'dot-dot segment' => ['/api/v1/files/landings/../../settings.php'],
            'encoded dot-dot' => ['/api/v1/files/landings/%2e%2e/x'],
            'encoded slash' => ['/api/v1/files/landings/a%2Fb'],
            'backslash' => ['/api/v1/files/landings/a%5Cb'],
            'null byte' => ['/api/v1/campaigns/5%00'],
            'empty segment' => ['/api/v1/campaigns//5'],
            'outside the prefix' => ['/admin/index.php'],
        ];
    }

    #[DataProvider('hostileRoutes')]
    public function testHostileRoutesAreRefused(string $uri): void
    {
        $this->expectException(ApiException::class);
        Request::resolveSegments($uri, []);
    }

    public function testRouterMatchesTypedPlaceholdersAndReportsAllowedMethods(): void
    {
        $router = new Router();
        $router->add('GET', '/campaigns/{id:int}', 'campaigns:read', static fn(): string => 'show');
        $router->add('DELETE', '/campaigns/{id:int}', 'campaigns:write', static fn(): string => 'delete');
        $router->add('GET', '/files/{type}/{folder}', 'files:read', static fn(): string => 'tree');

        $match = $router->match($this->request('GET', '/api/v1/campaigns/42'));
        $this->assertSame(['id' => '42'], $match['params']);
        $this->assertSame('campaigns:read', $match['scope']);
        $this->assertSame(['type' => 'landings', 'folder' => 'promo.v2'], $router->match($this->request('GET', '/api/v1/files/landings/promo.v2'))['params']);

        foreach (['/api/v1/campaigns/abc', '/api/v1/campaigns/0', '/api/v1/campaigns/-1', '/api/v1/campaigns/42/extra', '/api/v1/nope'] as $uri) {
            try {
                $router->match($this->request('GET', $uri));
                $this->fail("Expected 404 for {$uri}");
            } catch (ApiException $exception) {
                $this->assertSame(404, $exception->status, $uri);
            }
        }

        try {
            $router->match($this->request('POST', '/api/v1/campaigns/42'));
            $this->fail('Expected 405');
        } catch (ApiException $exception) {
            $this->assertSame(405, $exception->status);
            $this->assertSame('GET, DELETE', $exception->headers['Allow']);
        }
    }

    public function testJsonBodyMustBeAnObjectOfTheDeclaredTypeWithinTheSizeLimit(): void
    {
        $this->assertSame(['name' => 'x'], $this->request('POST', '/api/v1/campaigns', '{"name":"x"}')->json());
        $this->assertSame([], $this->request('POST', '/api/v1/campaigns', '')->json());

        foreach ([
            ['{"name":', 'application/json', 400],
            ['[1,2]', 'application/json', 400],
            ['"text"', 'application/json', 400],
            ['{"name":"x"}', 'text/plain', 415],
            ['{"pad":"' . str_repeat('a', 2048) . '"}', 'application/json', 413],
        ] as [$body, $contentType, $status]) {
            try {
                $this->request('POST', '/api/v1/campaigns', $body, $contentType, 1024)->json();
                $this->fail("Expected {$status}");
            } catch (ApiException $exception) {
                $this->assertSame($status, $exception->status);
            }
        }
    }

    public function testEveryRouteIsDescribedInTheOpenApiSpecification(): void
    {
        $moduleDir = __DIR__ . '/../../code/api/v1';
        preg_match_all("/->add\('([A-Z]+)', '([^']+)'/", (string)file_get_contents($moduleDir . '/src/Routes.php'), $matches, PREG_SET_ORDER);
        $routes = [];
        foreach ($matches as [, $method, $path]) {
            $routes[] = strtolower($method) . ' ' . str_replace(':int}', '}', $path);
        }
        $this->assertGreaterThan(40, count($routes));

        $specification = json_decode((string)file_get_contents($moduleDir . '/openapi.json'), true, 64, JSON_THROW_ON_ERROR);
        $documented = [];
        foreach ($specification['paths'] as $path => $operations) {
            foreach (array_keys($operations) as $method) {
                $documented[] = $method . ' ' . $path;
            }
        }

        // The root alias of /ping and the specification endpoint itself are not listed.
        $this->assertSame(['get /', 'get /openapi.json'], array_values(array_diff($routes, $documented)));
        $this->assertSame([], array_values(array_diff($documented, $routes)));
    }

    public function testEveryCallIsDocumentedWithARunnableExampleAndASampleResponse(): void
    {
        $specification = json_decode((string)file_get_contents(__DIR__ . '/../../code/api/v1/openapi.json'), true, 64, JSON_THROW_ON_ERROR);
        $reference = \GreenTds\ManagementApi\Docs\Reference::build($specification, 'https://tracker.example.com/api/v1');

        $operations = array_merge(...array_values($reference));
        $this->assertCount(58, $operations);
        foreach ($operations as $operation) {
            $call = $operation['method'] . ' ' . $operation['path'];
            $this->assertNotSame('', $operation['summary'], $call);
            $this->assertStringContainsString('"https://tracker.example.com/api/v1/', $operation['curl'], $call);
            $this->assertStringContainsString('Authorization: Bearer $TOKEN', $operation['curl'], $call);
            $this->assertStringNotContainsString('{', explode('"', $operation['curl'])[1], "{$call}: every path placeholder needs an example");
            $this->assertSame($operation['responseStatus'] === 204, $operation['response'] === null, "{$call}: sample response");
            if (in_array($operation['method'], ['PUT', 'PATCH'], true)) {
                $this->assertNotNull($operation['request'], "{$call}: sample request body");
            }
            foreach ($operation['parameters'] as $parameter) {
                $this->assertNotSame('', $parameter['description'], "{$call}: parameter {$parameter['name']} needs a description");
            }
        }
    }

    public function testCurlExamplesSurviveShellQuoting(): void
    {
        $specification = ['paths' => ['/files/{type}/{folder}/file' => ['put' => [
            'tags' => ['files'],
            'summary' => 'Write',
            'parameters' => [
                ['name' => 'type', 'in' => 'path', 'example' => 'landings'],
                ['name' => 'folder', 'in' => 'path', 'example' => 'my promo'],
                ['name' => 'path', 'in' => 'query', 'example' => 'js/app.js'],
            ],
            'requestBody' => ['content' => ['application/json' => ['example' => ['content' => "console.log('hi');"]]]],
            'responses' => ['200' => ['content' => ['application/json' => ['example' => ['data' => []]]]]],
        ]]]];

        $operation = \GreenTds\ManagementApi\Docs\Reference::build($specification)['files'][0];

        $this->assertStringContainsString('curl -X PUT "$BASE/files/landings/my%20promo/file?path=js%2Fapp.js"', $operation['curl']);
        $this->assertStringContainsString("console.log('\\''hi'\\'');", $operation['curl'], 'single quotes inside the JSON body are escaped for the shell');
    }

    public function testGeneratedReferenceDocsAreUpToDateAndFullyTranslated(): void
    {
        require_once __DIR__ . '/../tools/build_api_reference.php';
        $specification = json_decode((string)file_get_contents(__DIR__ . '/../../code/api/v1/openapi.json'), true, 64, JSON_THROW_ON_ERROR);
        $texts = require __DIR__ . '/../tools/api_reference_texts.php';

        $calls = [];
        $parameterDescriptions = [];
        foreach ($specification['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                $calls[] = strtoupper($method) . ' ' . $path;
                foreach ($operation['parameters'] ?? [] as $parameter) {
                    $parameterDescriptions[(string)($parameter['description'] ?? '')] = true;
                }
            }
        }
        $this->assertSame([], array_values(array_diff($calls, array_keys($texts['ru']['operations']))), 'calls without a Russian summary');
        $this->assertSame([], array_values(array_diff(array_keys($texts['ru']['operations']), $calls)), 'Russian texts for calls that no longer exist');
        $this->assertSame([], array_values(array_diff(array_keys($parameterDescriptions), array_keys($texts['ru']['parameters']))), 'parameter descriptions without a Russian version');

        foreach (build_api_reference_documents() as $language => $markdown) {
            $this->assertSame(
                $markdown,
                (string)@file_get_contents(__DIR__ . "/../../docs/{$language}/api-reference.md"),
                "docs/{$language}/api-reference.md is out of date: run php tests/tools/build_api_reference.php"
            );
        }
    }

    public function testWriteRoutesNeverRequireOnlyAReadScope(): void
    {
        preg_match_all(
            "/->add\('(POST|PUT|PATCH|DELETE)', '([^']+)', (null|Scopes::[A-Z_]+)/",
            (string)file_get_contents(__DIR__ . '/../../code/api/v1/src/Routes.php'),
            $matches,
            PREG_SET_ORDER
        );
        $this->assertNotEmpty($matches);
        foreach ($matches as [, $method, $path, $scope]) {
            // The ad-hoc report is a read that needs a request body.
            if ($path === '/campaigns/{id:int}/statistics/query') {
                $this->assertSame('Scopes::STATS_READ', $scope);
                continue;
            }
            $this->assertStringEndsWith('_WRITE', $scope, "{$method} {$path} must require a write scope");
        }
    }

    // ── Input ──

    public function testInputReadersEnforceTypesAndBounds(): void
    {
        $this->assertSame(5, Input::int(['n' => '5'], 'n', 1, 10));
        $this->assertSame(7, Input::int([], 'n', 1, 10, 7));
        $this->assertTrue(Input::bool(['b' => 'true'], 'b'));
        $this->assertSame(['a', 'b'], Input::stringList(['l' => 'a, b'], 'l'));
        $this->assertSame(['rules' => []], Input::structure(['f' => '{"rules":[]}'], 'f'));

        foreach ([
            static fn() => Input::int(['n' => '11'], 'n', 1, 10),
            static fn() => Input::int(['n' => '1.5'], 'n', 1, 10),
            static fn() => Input::int(['n' => []], 'n', 1, 10),
            static fn() => Input::string(['s' => "bad\0byte"], 's'),
            static fn() => Input::string(['s' => 123], 's'),
            static fn() => Input::string([], 's', 10, true),
            static fn() => Input::bool(['b' => 'maybe'], 'b'),
            static fn() => Input::enum(['e' => 'z'], 'e', ['a', 'b']),
            static fn() => Input::stringList(['l' => ['ok', ['nested']]], 'l'),
            static fn() => Input::structure(['f' => '{broken'], 'f'),
            static fn() => Input::rejectUnknown(['a' => 1, 'zzz' => 2], ['a']),
        ] as $index => $call) {
            try {
                $call();
                $this->fail("Expected reader #{$index} to reject its input");
            } catch (ApiException $exception) {
                $this->assertSame(422, $exception->status);
            }
        }
    }

    public function testDateRangeAcceptsDatesDateTimesAndTimestamps(): void
    {
        $range = DateRange::fromInput(['from' => '2026-11-28', 'to' => '2026-11-29'], 'UTC');
        $this->assertSame(strtotime('2026-11-28 00:00:00 UTC'), $range->start);
        $this->assertSame(strtotime('2026-11-29 23:59:59 UTC'), $range->end);

        $moscow = DateRange::fromInput(['from' => '2026-11-28', 'to' => '2026-11-28', 'timezone' => 'Europe/Moscow'], 'UTC');
        $this->assertSame(strtotime('2026-11-27 21:00:00 UTC'), $moscow->start, 'a calendar date means the whole day in the requested timezone');
        $this->assertSame('28.11.26', $moscow->legacyDate(false));

        $mixed = DateRange::fromInput(['from' => '1795824000', 'to' => '2026-11-28T12:30:00Z'], 'UTC');
        $this->assertSame(1795824000, $mixed->start);
        $this->assertSame(strtotime('2026-11-28 12:30:00 UTC'), $mixed->end);

        $today = DateRange::fromInput([], 'UTC', new DateTimeImmutable('2026-12-02 15:00:00 UTC'));
        $this->assertSame(strtotime('2026-12-02 00:00:00 UTC'), $today->start);
        $this->assertSame(strtotime('2026-12-02 23:59:59 UTC'), $today->end);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidRanges(): array
    {
        return [
            'reversed' => [['from' => '2026-12-05', 'to' => '2026-12-01']],
            'not a date' => [['from' => 'yesterday']],
            'impossible date' => [['from' => '2026-02-30']],
            'unknown timezone' => [['timezone' => 'Mars/Olympus']],
            'array' => [['from' => ['2026-12-01']]],
            'sql' => [['from' => "2026-12-01' OR 1=1"]],
        ];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('invalidRanges')]
    public function testDateRangeRejectsInvalidInput(array $input): void
    {
        $this->expectException(ApiException::class);
        DateRange::fromInput($input, 'UTC');
    }

    public function testFiltersAreNormalisedForTheTrackerQueryBuilders(): void
    {
        $filters = Filters::normalize([
            'condition' => 'or',
            'rules' => [
                ['field' => 'country', 'operator' => 'in', 'value' => 'US, DE'],
                ['field' => 'param.utm_source', 'operator' => '=', 'value' => 42],
                ['field' => 'status', 'operator' => 'is_null'],
            ],
        ], ['country', 'status']);

        $this->assertSame('OR', $filters['condition']);
        $this->assertSame(['US', 'DE'], $filters['rules'][0]['value']);
        $this->assertSame('42', $filters['rules'][1]['value']);
        $this->assertSame('', $filters['rules'][2]['value']);
        $this->assertSame([], Filters::normalize(null, ['country']));
        $this->assertSame([], Filters::normalize(['rules' => []], ['country']));
    }

    /** @return array<string, array{mixed}> */
    public static function invalidFilters(): array
    {
        return [
            'unknown field' => [['rules' => [['field' => 'ip', 'operator' => '=', 'value' => '1']]]],
            'injection in param name' => [['rules' => [['field' => "param.x') OR 1=1--", 'operator' => '=', 'value' => '1']]]],
            'unknown operator' => [['rules' => [['field' => 'country', 'operator' => 'LIKE', 'value' => '%']]]],
            'empty in-list' => [['rules' => [['field' => 'country', 'operator' => 'in', 'value' => []]]]],
            'nested value' => [['rules' => [['field' => 'country', 'operator' => '=', 'value' => ['a' => 1]]]]],
            'boolean value' => [['rules' => [['field' => 'country', 'operator' => '=', 'value' => true]]]],
            'control characters' => [['rules' => [['field' => 'country', 'operator' => '=', 'value' => "US\0"]]]],
            'bad condition' => [['condition' => 'XOR', 'rules' => []]],
            'extra keys' => [['rules' => [], 'sql' => 'DROP TABLE clicks']],
            'not an object' => ['country=US'],
            'list instead of object' => [[['field' => 'country']]],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function testUnknownOrMalformedFiltersAreAnErrorNotSilentlyIgnored(mixed $filters): void
    {
        $this->expectException(ApiException::class);
        Filters::normalize($filters, ['country', 'status']);
    }

    // ── Files ──

    /** @return array<string, array{string}> */
    public static function unsafePaths(): array
    {
        return [
            'parent' => ['../settings.php'],
            'nested parent' => ['css/../../x'],
            'absolute' => ['/etc/passwd'],
            'backslash' => ['css\\..\\x'],
            'current dir' => ['./x'],
            'hidden file' => ['.htaccess'],
            'hidden nested' => ['css/.user.ini'],
            'double slash' => ['css//x'],
            'null byte' => ["index.php\0.txt"],
            'empty' => [''],
            'windows stream' => ['index.php:hidden'],
        ];
    }

    #[DataProvider('unsafePaths')]
    public function testUnsafeRelativePathsAreRejected(string $path): void
    {
        $this->expectException(ApiException::class);
        SafePath::segments($path);
    }

    public function testPathsResolveInsideTheBaseAndSymlinksCannotEscapeIt(): void
    {
        $base = $this->directory . '/landing';
        mkdir($base . '/css', 0777, true);
        file_put_contents($base . '/css/site.css', 'body{}');
        $outside = $this->directory . '/outside';
        mkdir($outside);
        file_put_contents($outside . '/secret.txt', 'secret');
        symlink($outside, $base . '/escape');
        symlink($base . '/css', $base . '/alias');

        $this->assertSame(realpath($base) . '/css/site.css', SafePath::resolve($base, SafePath::segments('css/site.css')));
        $this->assertSame(realpath($base) . '/new/deep/file.js', SafePath::resolve($base, SafePath::segments('new/deep/file.js')));
        $this->assertSame(realpath($base) . '/css/site.css', SafePath::resolve($base, SafePath::segments('alias/site.css')), 'links that stay inside are fine');

        foreach (['escape/secret.txt', 'escape/new.txt', 'escape'] as $path) {
            try {
                SafePath::resolve($base, SafePath::segments($path));
                $this->fail("Expected '{$path}' to be refused");
            } catch (ApiException $exception) {
                $this->assertSame(403, $exception->status);
            }
        }
    }

    public function testDeleteRecursiveRemovesLinksWithoutFollowingThem(): void
    {
        $victim = $this->directory . '/keep';
        mkdir($victim);
        file_put_contents($victim . '/data.txt', 'keep me');
        $tree = $this->directory . '/tree';
        mkdir($tree . '/sub', 0777, true);
        file_put_contents($tree . '/sub/a.txt', 'a');
        symlink($victim, $tree . '/link');

        $this->assertTrue(SafePath::deleteRecursive($tree));
        $this->assertDirectoryDoesNotExist($tree);
        $this->assertFileExists($victim . '/data.txt');
    }

    public function testArchiveIsInstalledAndHiddenOrMacMetadataEntriesAreDropped(): void
    {
        $archive = $this->zip([
            'index.html' => '<h1>ok</h1>',
            'css/site.css' => 'body{}',
            '.env' => 'SECRET=1',
            'css/.htaccess' => 'x',
            '__MACOSX/._index.html' => 'junk',
        ]);
        $target = $this->directory . '/installed';

        $result = (new ZipInstaller(1024 * 1024, 100))->install($archive, $target);

        $this->assertSame(['files' => 2, 'bytes' => 17], $result);
        $this->assertFileExists($target . '/index.html');
        $this->assertFileExists($target . '/css/site.css');
        $this->assertFileDoesNotExist($target . '/.env');
        $this->assertFileDoesNotExist($target . '/css/.htaccess');
        $this->assertDirectoryDoesNotExist($target . '/__MACOSX');
    }

    public function testSingleWrappingDirectoryIsStripped(): void
    {
        $archive = $this->zip(['land/index.php' => '<?php echo 1;', 'land/js/app.js' => '1']);
        $target = $this->directory . '/wrapped';

        (new ZipInstaller(1024 * 1024, 100))->install($archive, $target);

        $this->assertFileExists($target . '/index.php');
        $this->assertFileExists($target . '/js/app.js');
    }

    /** @return array<string, array{array<string, string>, int, int, bool}> */
    public static function rejectedArchives(): array
    {
        return [
            'zip slip' => [['index.html' => 'x', '../../evil.php' => '<?php'], 1024, 100, false],
            'absolute path' => [['index.html' => 'x', '/etc/cron.d/evil' => 'x'], 1024, 100, false],
            'symbolic link' => [['index.html' => 'x', 'link' => '/etc/passwd'], 1024, 100, true],
            'no index' => [['readme.txt' => 'x'], 1024, 100, false],
            'two top-level directories' => [['a/index.html' => 'x', 'b/index.html' => 'x'], 1024, 100, false],
            'too large when unpacked' => [['index.html' => 'x', 'big.bin' => 'PAD'], 512, 100, false],
            'too many entries' => [['index.html' => 'x', 'a.txt' => 'a', 'b.txt' => 'b'], 1024, 2, false],
        ];
    }

    /** @param array<string, string> $entries */
    #[DataProvider('rejectedArchives')]
    public function testHostileOrInvalidArchivesLeaveNothingBehind(array $entries, int $maxBytes, int $maxEntries, bool $linkLast): void
    {
        if (isset($entries['big.bin'])) {
            $entries['big.bin'] = str_repeat('0', 4096);
        }
        $archive = $this->zip($entries, $linkLast ? 'link' : null);
        $target = $this->directory . '/rejected';

        try {
            (new ZipInstaller($maxBytes, $maxEntries))->install($archive, $target);
            $this->fail('Expected the archive to be rejected');
        } catch (ApiException $exception) {
            $this->assertSame(422, $exception->status);
        }

        $this->assertFileDoesNotExist($target);
        $this->assertSame([], glob($this->directory . '/rejected.upload-*') ?: [], 'no staging directory is left behind');
        $this->assertFileDoesNotExist(dirname($this->directory) . '/evil.php');
    }

    public function testNonArchiveUploadIsRejected(): void
    {
        $path = $this->directory . '/fake.zip';
        file_put_contents($path, 'this is not a zip');

        $this->expectException(ApiException::class);
        (new ZipInstaller(1024, 10))->install($path, $this->directory . '/never');
    }

    /**
     * @param array<string, string> $entries
     */
    private function zip(array $entries, ?string $symlinkEntry = null): string
    {
        $path = $this->directory . '/archive-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::CREATE));
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
            if ($name === $symlinkEntry) {
                $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, (0120777 << 16));
            }
        }
        $zip->close();
        return $path;
    }

    private function request(
        string $method,
        string $uri,
        string $body = '',
        string $contentType = 'application/json',
        int $maxBodyBytes = 1024 * 1024,
    ): Request {
        $query = [];
        parse_str((string)parse_url($uri, PHP_URL_QUERY), $query);
        return new Request(
            $method,
            Request::resolveSegments($uri, $query),
            $query,
            ['content-type' => $contentType, 'content-length' => (string)strlen($body)],
            ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '127.0.0.1'],
            [],
            [],
            static fn(int $limit): string => substr($body, 0, $limit),
            $maxBodyBytes,
        );
    }
}
