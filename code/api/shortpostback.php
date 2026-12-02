<?php

// Short postback addresses for partners that cannot send the full parameter set:
//   /join?ref={clickid}                               -> status "reg", payout 0
//   /fund?ref={clickid}&sum={payout}&order={tid}      -> status "dep" (or "redep")
// All validation, authentication and conversion deduplication stay in the
// shared postback handler. The web server routes /join and /fund here.
$route = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
if (!in_array($route, ['/join', '/fund'], true)) {
    http_response_code(404);
    exit('Not Found');
}

foreach (['_GET', '_POST'] as $inputName) {
    $input = is_array($GLOBALS[$inputName] ?? null) ? $GLOBALS[$inputName] : [];
    $mapped = [];
    $aliases = $route === '/fund'
        ? ['ref' => 'clickid', 'sum' => 'payout', 'order' => 'tid', 'pbkey' => 'pbkey']
        : ['ref' => 'clickid', 'pbkey' => 'pbkey'];
    foreach ($aliases as $external => $internal) {
        if (array_key_exists($external, $input)) {
            $mapped[$internal] = $input[$external];
        }
    }
    $GLOBALS[$inputName] = $mapped;
}

require_once __DIR__ . '/../conversion.php';

// These values belong to the endpoint and cannot be overridden by callers.
$_GET['status'] = $route === '/join' ? 'reg' : short_postback_fund_status();
$_GET['currency'] = 'USD';
if ($route === '/join') {
    $_GET['payout'] = '0';
}

require __DIR__ . '/postback.php';

/**
 * First deposit of a click => 'dep'. Any later deposit => 'redep', but only if the
 * click's campaign has a status with alias 'redep'; otherwise stay on 'dep' so
 * campaigns without that status keep accepting repeats as before.
 */
function short_postback_fund_status(): string
{
    global $db;
    $clickid = trim((string)($_GET['clickid'] ?? $_POST['clickid'] ?? ''));
    if ($clickid === '' || !is_string($_GET['clickid'] ?? $_POST['clickid'] ?? null)) {
        return 'dep';
    }
    $click = $db->get_click_by_clickid($clickid);
    if ($click === []) {
        return 'dep';
    }
    $campaign = new Campaign((int)$click['campaign_id'], $db->get_campaign_settings((int)$click['campaign_id']));
    $depStatus = $campaign->conversions->resolveStatus('dep');
    $redepStatus = $campaign->conversions->resolveStatus('redep');
    if ($depStatus === null || $redepStatus === null || $redepStatus === $depStatus) {
        return 'dep';
    }
    return $db->click_has_conversion_status($clickid, $depStatus) ? 'redep' : 'dep';
}
