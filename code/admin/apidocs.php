<?php

/**
 * Admin panel page "API": the Management API reference for this installation,
 * rendered from api/v1/openapi.json, with the real base URL in every example.
 *
 *   apidocs.php                    the page
 *   apidocs.php?format=markdown    the same reference as one Markdown file
 *   apidocs.php?format=openapi     the OpenAPI specification
 */

use GreenTds\ManagementApi\Docs\MarkdownRenderer;
use GreenTds\ManagementApi\Docs\Reference;
use GreenTds\ManagementApi\Security\Scopes;
use GreenTds\ManagementApi\Security\Storage;
use GreenTds\ManagementApi\Security\TokenStore;

require_once __DIR__ . '/securitycheck.php';
require_once __DIR__ . '/../logging.php';
require_once __DIR__ . '/../db/db.php';
require_once __DIR__ . '/../api/v1/src/bootstrap.php';

function apidocs_h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Escapes text and renders the two bits of Markdown the specification uses: `code` and **bold**. */
function apidocs_inline(string $text): string
{
    $html = apidocs_h($text);
    $html = (string)preg_replace('/`([^`]+)`/', '<code>$1</code>', $html);
    return (string)preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $html);
}

$gs = $db->get_common_settings();
$tz = (string)($gs['statistics']['timezone'] ?? 'UTC');
if (!in_array($tz, timezone_identifiers_list(), true)) {
    $tz = 'UTC';
}

$moduleDir = dirname(__DIR__) . '/api/v1';
$specificationJson = (string)@file_get_contents($moduleDir . '/openapi.json');
$specification = json_decode($specificationJson, true);
if (!is_array($specification)) {
    http_response_code(500);
    exit('The Management API specification (api/v1/openapi.json) is missing or invalid.');
}
$baseUrl = get_tds_path(true, true) . 'api/v1';

$sectionTitles = [
    'general' => 'General', 'campaigns' => 'Campaigns', 'statistics' => 'Statistics', 'clicks' => 'Click logs',
    'settings' => 'Settings', 'files' => 'Landing and Safe Page files', 'system' => 'System',
];

$format = (string)($_GET['format'] ?? '');
if ($format === 'openapi') {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="greentds-openapi.json"');
    echo $specificationJson;
    exit;
}
if ($format === 'markdown') {
    $texts = [
        'title' => 'GreenTDS Management API — endpoint reference',
        'generated' => '> Base URL of this installation: `' . $baseUrl . '`',
        'intro' => "Every request carries `Authorization: Bearer <token>`. Success: `{\"data\": ..., \"meta\": {...}}`; "
            . "error: `{\"error\": {\"code\", \"message\", \"details\"}, \"requestId\"}`. "
            . "Request bodies are JSON. In campaign settings objects are merged key by key and arrays are replaced as a whole.\n\n"
            . "```bash\nexport BASE=" . $baseUrl . "\nexport TOKEN=gtds_...\n```",
        'contents' => 'Contents', 'sections' => $sectionTitles,
        'call' => 'Call', 'action' => 'What it does', 'scope' => 'Scope', 'anyToken' => 'any valid token',
        'parameter' => 'Parameter', 'where' => 'In', 'type' => 'Type', 'description' => 'Description',
        'in' => ['path' => 'path', 'query' => 'query'], 'required' => 'Required.', 'default' => 'Default',
        'request' => 'Request', 'response' => 'Response', 'noBody' => 'no body',
    ];
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="greentds-api-reference.md"');
    echo MarkdownRenderer::render(Reference::build($specification), $texts);
    exit;
}

$reference = Reference::build($specification, $baseUrl);
$operationCount = array_sum(array_map('count', $reference));

$tokens = [];
$storage = new Storage(Storage::pathFor(dirname(__DIR__)));
if ($storage->exists()) {
    try {
        $tokens = (new TokenStore($storage))->all();
    } catch (Throwable $exception) {
        gtds_log('warning', 'admin', 'API token list is unavailable: ' . $exception->getMessage());
    }
}
$now = time();
$activeTokens = array_filter(
    $tokens,
    static fn(array $token): bool => $token['revoked_at'] === null && ($token['expires_at'] === null || (int)$token['expires_at'] > $now)
);
$formatTime = static function (mixed $timestamp) use ($tz): string {
    return $timestamp === null
        ? '—'
        : (new DateTimeImmutable('@' . (int)$timestamp))->setTimezone(new DateTimeZone($tz))->format('d.m.y H:i');
};
?>
<!doctype html>
<html lang="en">
<?php include __DIR__ . '/head.php'; ?>
<link rel="stylesheet" href="<?=get_admin_url_path()?>css/apidocs.css?v=<?=filemtime(__DIR__ . '/css/apidocs.css')?>">
<body class="apidocs-page">
<?php include __DIR__ . '/header.php'; ?>

<main class="all-content-wrapper apidocs-content">
    <nav class="apidocs-nav" aria-label="API sections">
        <a class="apidocs-nav-top" href="#overview">Overview</a>
        <?php foreach ($reference as $section => $operations): ?>
        <div class="apidocs-nav-group">
            <a class="apidocs-nav-section" href="#section-<?=apidocs_h($section)?>"><?=apidocs_h($sectionTitles[$section])?></a>
            <?php foreach ($operations as $operation): ?>
            <a class="apidocs-nav-item" href="#<?=apidocs_h($operation['anchor'])?>" title="<?=apidocs_h($operation['summary'])?>">
                <span class="apidocs-method apidocs-method-<?=strtolower($operation['method'])?>"><?=apidocs_h($operation['method'])?></span>
                <span class="apidocs-nav-path"><?=apidocs_h($operation['path'])?></span>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </nav>

    <div class="apidocs-body">
        <section class="apidocs-card" id="overview">
            <div class="apidocs-card-head">
                <h1>Management API</h1>
                <div class="apidocs-downloads">
                    <a class="btn btn-outline-info" href="apidocs.php?format=markdown" title="The whole reference as one Markdown file — convenient to give to a developer or a language model"><i class="bi bi-markdown"></i> Markdown</a>
                    <a class="btn btn-outline-info" href="apidocs.php?format=openapi" title="OpenAPI 3.1 specification for Postman, code generators and API clients"><i class="bi bi-filetype-json"></i> OpenAPI</a>
                </div>
            </div>
            <p>Everything the admin panel does is available over HTTP: campaigns, flows and postbacks, statistics with any filters, click logs, settings, landing files, backups. This page lists all <?=$operationCount?> calls with ready-to-run examples for this installation.</p>

            <div class="apidocs-facts">
                <div><span>Base URL</span><code id="apidocsBaseUrl"><?=apidocs_h($baseUrl)?></code></div>
                <div><span>Authentication</span><code>Authorization: Bearer gtds_…</code></div>
                <div><span>Format</span><code>application/json</code></div>
                <div><span>Status</span>
                    <?php if ($activeTokens !== []): ?>
                    <strong class="apidocs-on">enabled · <?=count($activeTokens)?> active <?=count($activeTokens) === 1 ? 'token' : 'tokens'?></strong>
                    <?php else: ?>
                    <strong class="apidocs-off">off — no active tokens, every call answers 404</strong>
                    <?php endif; ?>
                </div>
            </div>

            <h2>Tokens</h2>
            <p>Tokens are issued on the server only — there is no HTTP call that creates one. Run from the tracker directory (in Docker: <code>docker exec -u www-data greentds-php …</code>):</p>
            <pre class="apidocs-code"><button type="button" class="apidocs-copy" title="Copy"><i class="bi bi-clipboard"></i></button><code>php api/v1/bin/token.php create --name="Reports" --scopes=stats:read,campaigns:read
php api/v1/bin/token.php create --name="Full access" --scopes='*' --ips=203.0.113.7 --expires-days=90
php api/v1/bin/token.php list
php api/v1/bin/token.php revoke --id=&lt;token id&gt;</code></pre>

            <?php if ($tokens !== []): ?>
            <div class="apidocs-table-wrap">
                <table class="apidocs-table">
                    <thead><tr><th>Token id</th><th>Name</th><th>Scopes</th><th>Allowed addresses</th><th>State</th><th>Expires</th><th>Last used</th></tr></thead>
                    <tbody>
                    <?php foreach ($tokens as $token):
                        $state = $token['revoked_at'] !== null ? 'revoked'
                            : ($token['expires_at'] !== null && (int)$token['expires_at'] <= $now ? 'expired' : 'active'); ?>
                        <tr class="apidocs-token-<?=$state?>">
                            <td><code><?=apidocs_h($token['id'])?></code></td>
                            <td><?=apidocs_h($token['name'])?></td>
                            <td><?=apidocs_h(implode(', ', $token['scopes']))?></td>
                            <td><?=$token['allowed_ips'] === [] ? 'any' : apidocs_h(implode(', ', $token['allowed_ips']))?></td>
                            <td><?=$state?></td>
                            <td><?=apidocs_h($formatTime($token['expires_at']))?></td>
                            <td><?=apidocs_h($formatTime($token['last_used_at']))?><?=$token['last_used_ip'] !== null ? ' · ' . apidocs_h($token['last_used_ip']) : ''?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

            <h2>Scopes</h2>
            <div class="apidocs-table-wrap">
                <table class="apidocs-table">
                    <tbody>
                    <?php foreach (Scopes::catalogue() as $scope => $description): ?>
                        <tr><td><code><?=apidocs_h($scope)?></code></td><td><?=apidocs_h($description)?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <h2>Conventions</h2>
            <ul class="apidocs-list">
                <li>Success: <code>{"data": …, "meta": {…}}</code>. Error: <code>{"error": {"code", "message", "details"}, "requestId"}</code>.</li>
                <li>Statuses: <code>200</code>/<code>201</code> success, <code>204</code> success without a body, <code>401</code> no valid token, <code>403</code> missing scope, <code>404</code> not found, <code>409</code> conflict, <code>422</code> invalid data (<code>details.field</code> names the field), <code>429</code> rate limited.</li>
                <li>Periods: <code>from</code> and <code>to</code> (inclusive) accept <code>YYYY-MM-DD</code>, an ISO 8601 date-time or a Unix timestamp; without them the period is today.</li>
                <li>Report filters: <code>{"condition": "AND"|"OR", "rules": [{"field", "operator", "value"}]}</code> with operators <code>=</code>, <code>!=</code>, <code>in</code>, <code>not_in</code>, <code>is_null</code>, <code>is_not_null</code>. Any URL parameter captured with a click is addressable as <code>param.&lt;name&gt;</code>.</li>
                <li>Campaign settings (<code>PATCH /campaigns/{id}</code>): objects are merged key by key, <strong>arrays are replaced as a whole</strong> — send the complete list of flows or postbacks.</li>
                <li>Flow and Safe Page filters use the campaign editor's rule format: <code>{"condition", "rules": [{"id", "field", "type": "string", "input": "text", "operator", "value"}], "valid": true}</code>. Flows are tried top to bottom; the first one whose filters match gets the visitor, and a flow without filters matches everyone.</li>
            </ul>
        </section>

        <?php foreach ($reference as $section => $operations): ?>
        <h2 class="apidocs-section-title" id="section-<?=apidocs_h($section)?>"><?=apidocs_h($sectionTitles[$section])?></h2>
        <?php foreach ($operations as $operation): ?>
        <section class="apidocs-card apidocs-endpoint" id="<?=apidocs_h($operation['anchor'])?>">
            <div class="apidocs-endpoint-head">
                <span class="apidocs-method apidocs-method-<?=strtolower($operation['method'])?>"><?=apidocs_h($operation['method'])?></span>
                <code class="apidocs-path"><?=apidocs_h($operation['path'])?></code>
                <span class="apidocs-scope" title="Permission the token needs"><?=$operation['scope'] === null ? 'any token' : apidocs_h($operation['scope'])?></span>
            </div>
            <p class="apidocs-summary"><?=apidocs_h($operation['summary'])?></p>
            <?php if ($operation['description'] !== ''): ?>
            <p class="apidocs-description"><?=apidocs_inline($operation['description'])?></p>
            <?php endif; ?>

            <?php if ($operation['parameters'] !== []): ?>
            <div class="apidocs-table-wrap">
                <table class="apidocs-table">
                    <thead><tr><th>Parameter</th><th>In</th><th>Type</th><th>Description</th></tr></thead>
                    <tbody>
                    <?php foreach ($operation['parameters'] as $parameter): ?>
                        <tr>
                            <td><code><?=apidocs_h($parameter['name'])?></code><?=$parameter['required'] ? ' <span class="apidocs-required">required</span>' : ''?></td>
                            <td><?=apidocs_h($parameter['in'])?></td>
                            <td><?=apidocs_h($parameter['type'])?></td>
                            <td><?=apidocs_h($parameter['description'])?><?=$parameter['default'] !== null ? ' Default: <code>' . apidocs_h(is_bool($parameter['default']) ? ($parameter['default'] ? 'true' : 'false') : $parameter['default']) . '</code>' : ''?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

            <div class="apidocs-example-label">Request</div>
            <pre class="apidocs-code"><button type="button" class="apidocs-copy" title="Copy"><i class="bi bi-clipboard"></i></button><code><?=apidocs_h($operation['curl'])?></code></pre>

            <div class="apidocs-example-label">Response <span class="apidocs-status"><?=(int)$operation['responseStatus']?></span><?=$operation['response'] === null ? ' <span class="apidocs-nobody">no body</span>' : ''?></div>
            <?php if ($operation['response'] !== null): ?>
            <pre class="apidocs-code apidocs-response"><button type="button" class="apidocs-copy" title="Copy"><i class="bi bi-clipboard"></i></button><code><?=apidocs_h($operation['response'])?></code></pre>
            <?php endif; ?>
        </section>
        <?php endforeach; ?>
        <?php endforeach; ?>
    </div>
</main>

<script>
document.querySelectorAll('.apidocs-copy').forEach((button) => {
    button.addEventListener('click', async () => {
        const code = button.parentElement.querySelector('code');
        try {
            await navigator.clipboard.writeText(code.textContent);
            button.classList.add('copied');
            setTimeout(() => button.classList.remove('copied'), 1200);
        } catch (error) {
            window.getSelection().selectAllChildren(code);
        }
    });
});
</script>
</body>
</html>
