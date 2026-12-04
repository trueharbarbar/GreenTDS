<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Controller;

use CampaignDomainException;
use RuntimeException;
use GreenTds\ManagementApi\Context;
use GreenTds\ManagementApi\Http\ApiException;
use GreenTds\ManagementApi\Http\JsonResponse;
use GreenTds\ManagementApi\Http\Request;
use GreenTds\ManagementApi\Support\Campaigns;
use GreenTds\ManagementApi\Support\Input;

/**
 * Campaign CRUD. Settings go through exactly the same normalisers and
 * validators as the admin panel's campaign editor.
 */
final class CampaignController
{
    /** Settings sections whose validators need the complete section, not a fragment. */
    private const CROSS_VALIDATED_SECTIONS = ['events', 'conversions', 'postback'];

    private readonly Campaigns $campaigns;

    public function __construct(private readonly Context $context)
    {
        $this->campaigns = new Campaigns($context->db);
    }

    public function index(): JsonResponse
    {
        $list = [];
        foreach ($this->context->db->get_campaign_runtime_rows() as $row) {
            $list[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'alias' => (string)($row['settings']['alias'] ?? ''),
                'domains' => array_values((array)($row['settings']['domains'] ?? [])),
            ];
        }
        usort($list, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return JsonResponse::ok($list);
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): JsonResponse
    {
        $id = (int)$params['id'];
        return JsonResponse::ok($this->campaigns->require($id), ['postbackGuide' => "/campaigns/{$id}/postback-guide"]);
    }

    public function create(Request $request): JsonResponse
    {
        $body = $request->json();
        Input::rejectUnknown($body, ['name', 'settings']);
        $name = self::readName($body);
        $settings = self::readSettings($body);

        $db = $this->context->db;
        $id = $db->add_campaign($name);
        if (!is_int($id)) {
            throw new RuntimeException('Tracker refused to create the campaign');
        }

        if ($settings !== null) {
            try {
                $this->applySettings($id, $settings);
            } catch (\Throwable $exception) {
                // Do not leave a half-configured campaign behind.
                $db->delete_campaign($id);
                throw $exception;
            }
        }

        return JsonResponse::created($this->campaigns->require($id), ['Location' => Request::ROUTE_MARKER . '/campaigns/' . $id]);
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): JsonResponse
    {
        $id = (int)$params['id'];
        $this->campaigns->require($id);

        $body = $request->json();
        Input::rejectUnknown($body, ['name', 'settings']);
        $name = array_key_exists('name', $body) ? self::readName($body) : null;
        $settings = self::readSettings($body);
        if ($name === null && $settings === null) {
            throw ApiException::validation("Provide 'name' and/or 'settings'.");
        }

        if ($settings !== null) {
            $this->applySettings($id, $settings);
        }
        if ($name !== null && !$this->context->db->rename_campaign($id, $name)) {
            throw new RuntimeException("Tracker refused to rename campaign {$id}");
        }

        return JsonResponse::ok($this->campaigns->require($id));
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): JsonResponse
    {
        $id = (int)$params['id'];
        $this->campaigns->require($id);
        if (!$this->context->db->delete_campaign($id)) {
            throw new RuntimeException("Tracker refused to delete campaign {$id}");
        }
        return JsonResponse::noContent();
    }

    /** @param array<string, string> $params */
    public function clone(Request $request, array $params): JsonResponse
    {
        $sourceId = (int)$params['id'];
        $this->campaigns->require($sourceId);

        $body = $request->json();
        Input::rejectUnknown($body, ['name']);
        $name = self::readName($body);

        $db = $this->context->db;
        $cloneId = $db->clone_campaign($sourceId);
        if (!is_int($cloneId)) {
            throw new RuntimeException("Tracker refused to clone campaign {$sourceId}");
        }
        // The tracker copies the source's API key verbatim; two campaigns sharing a
        // key would make PHP Connect ambiguous, so the clone gets a key of its own.
        $settings = $db->get_campaign_settings($cloneId);
        $settings['apikey'] = self::generateApiKey();
        if (!$db->rename_campaign($cloneId, $name) || !$db->save_campaign_settings($cloneId, $settings)) {
            $db->delete_campaign($cloneId);
            throw new RuntimeException("Tracker refused to finish cloning campaign {$sourceId}");
        }

        return JsonResponse::created($this->campaigns->require($cloneId), ['Location' => Request::ROUTE_MARKER . '/campaigns/' . $cloneId]);
    }

    /**
     * The campaign's conversion status catalog: built-in and custom statuses with
     * their incoming aliases and repeat rules.
     *
     * @param array<string, string> $params
     */
    public function statuses(Request $request, array $params): JsonResponse
    {
        $id = (int)$params['id'];
        $this->campaigns->require($id);
        return JsonResponse::ok(array_map(
            self::presentStatus(...),
            $this->readStatusCatalog($id)
        ), ['postbackGuide' => "/campaigns/{$id}/postback-guide"]);
    }

    /**
     * Adds a custom status, e.g. DepAttempt, or a repeat status such as Dep2
     * (assigned automatically to the 2nd Dep of a click).
     *
     * @param array<string, string> $params
     */
    public function createStatus(Request $request, array $params): JsonResponse
    {
        $id = (int)$params['id'];
        $this->campaigns->require($id);
        $body = $request->json();
        Input::rejectUnknown($body, ['name', 'aliases', 'repeat', 'per_click', 'revenue', 'sets_click_status']);
        $name = trim((string)Input::string($body, 'name', 64, true));

        $catalog = $this->readStatusCatalog($id);
        if (self::findStatus($catalog, $name) !== null) {
            throw ApiException::conflict("Conversion status {$name} already exists.", [], 'status_exists');
        }
        $row = ['name' => $name, 'aliases' => self::readAliases($body)];
        if (array_key_exists('repeat', $body) && $body['repeat'] !== null) {
            $row['repeat'] = self::readRepeat($body['repeat']);
        }
        if (array_key_exists('per_click', $body)) {
            $row['per_click'] = self::readPerClick($body);
        }
        foreach (['revenue', 'sets_click_status'] as $flag) {
            if (array_key_exists($flag, $body)) {
                $row[$flag] = Input::bool($body, $flag, true);
            }
        }
        $catalog[] = $row;
        $this->applySettings($id, ['conversions' => ['statuses' => $catalog]]);

        $saved = self::findStatus($this->readStatusCatalog($id), $name);
        return JsonResponse::created(
            self::presentStatus($saved ?? $row),
            ['Location' => Request::ROUTE_MARKER . '/campaigns/' . $id . '/conversion-statuses/' . rawurlencode($name)]
        );
    }

    /**
     * Changes aliases and/or the repeat rule of a status. The name is immutable,
     * because clicks, history and reports refer to it.
     *
     * @param array<string, string> $params
     */
    public function updateStatus(Request $request, array $params): JsonResponse
    {
        $id = (int)$params['id'];
        $this->campaigns->require($id);
        $body = $request->json();
        $fields = ['aliases', 'repeat', 'per_click', 'revenue', 'sets_click_status'];
        Input::rejectUnknown($body, $fields);
        if (array_intersect($fields, array_keys($body)) === []) {
            throw ApiException::validation("Provide at least one of 'aliases', 'repeat', 'per_click', 'revenue', 'sets_click_status'.");
        }

        $catalog = $this->readStatusCatalog($id);
        $index = self::findStatus($catalog, $params['status'], true);
        if ($index === null) {
            throw ApiException::notFound("Conversion status {$params['status']} not found.");
        }
        if (array_key_exists('aliases', $body)) {
            $catalog[$index]['aliases'] = self::readAliases($body);
        }
        if (array_key_exists('repeat', $body)) {
            if ($body['repeat'] === null) {
                unset($catalog[$index]['repeat']);
            } else {
                $catalog[$index]['repeat'] = self::readRepeat($body['repeat']);
            }
        }
        if (array_key_exists('per_click', $body)) {
            $catalog[$index]['per_click'] = self::readPerClick($body);
        }
        foreach (['revenue', 'sets_click_status'] as $flag) {
            if (array_key_exists($flag, $body)) {
                $catalog[$index][$flag] = Input::bool($body, $flag, true);
            }
        }
        $name = $catalog[$index]['name'];
        $this->applySettings($id, ['conversions' => ['statuses' => $catalog]]);

        return JsonResponse::ok(self::presentStatus(self::findStatus($this->readStatusCatalog($id), $name)));
    }

    /**
     * Removes a custom status. History, click snapshots and reports keep the name;
     * new postbacks with it or its aliases are rejected as unknown.
     *
     * @param array<string, string> $params
     */
    public function deleteStatus(Request $request, array $params): JsonResponse
    {
        $id = (int)$params['id'];
        $this->campaigns->require($id);
        $catalog = $this->readStatusCatalog($id);
        $index = self::findStatus($catalog, $params['status'], true);
        if ($index === null) {
            throw ApiException::notFound("Conversion status {$params['status']} not found.");
        }
        $name = $catalog[$index]['name'];
        if (in_array($name, \ConversionStatus::BUILT_INS, true)) {
            throw ApiException::validation("Built-in conversion status {$name} cannot be removed.");
        }
        $dependants = array_values(array_map(
            static fn(array $status): string => $status['name'],
            array_filter($catalog, static fn(array $status): bool => strcasecmp((string)($status['repeat']['of'] ?? ''), $name) === 0)
        ));
        if ($dependants !== []) {
            throw ApiException::validation(
                "Remove or change the repeat statuses of {$name} first.",
                ['statuses' => $dependants]
            );
        }
        array_splice($catalog, $index, 1);
        $this->applySettings($id, ['conversions' => ['statuses' => $catalog]]);
        return JsonResponse::noContent();
    }

    /**
     * Everything an affiliate manager or an agent needs to connect a partner to this
     * campaign: where to send postbacks, which parameters and statuses are accepted,
     * ready URLs per status and what every response code means.
     *
     * @param array<string, string> $params
     */
    public function postbackGuide(Request $request, array $params): JsonResponse
    {
        $id = (int)$params['id'];
        $campaign = $this->campaigns->require($id);
        $settings = is_array($campaign['settings'] ?? null) ? $campaign['settings'] : [];
        $conversions = \ConversionSettings::fromArray(is_array($settings['conversions'] ?? null) ? $settings['conversions'] : []);
        $pbkeyRequired = !empty($settings['postback']['pbkey']['enabled']);

        $scheme = $request->isSecure() ? 'https' : 'http';
        $hosts = array_values(array_filter(array_map('strval', (array)($settings['domains'] ?? []))));
        if ($hosts === []) {
            $hosts = [$request->host()];
        }
        $base = $scheme . '://' . $hosts[0];
        $tidParameter = $conversions->transactionIdParameters[0] ?? 'tid';
        $key = $pbkeyRequired ? '&pbkey=<key>' : '';
        $url = static fn(string $status, bool $paid): string => $base . '/api/postback.php?clickid={clickid_macro}&status=' . str_replace(['%7B', '%7D'], ['{', '}'], rawurlencode($status))
            . ($paid ? '&payout={payout_macro}&currency=USD&' . $tidParameter . '={transaction_id_macro}' : '') . $key;

        $statuses = [];
        foreach ($conversions->statuses as $status) {
            $incoming = $status->aliases[0] ?? strtolower($status->name);
            $row = [
                'name' => $status->name,
                'send' => array_values(array_unique(array_merge([$status->name], $status->aliases))),
                'per_click' => $status->perClick,
                'revenue' => $status->revenue,
                'sets_click_status' => $status->setsClickStatus,
                'repeat' => $status->repeat,
                'exampleUrl' => $url($incoming, !in_array($status->name, ['Reject', 'Trash'], true)),
            ];
            if ($status->repeat !== null) {
                $row['exampleUrl'] = null;
                $row['note'] = "Assigned automatically to conversion #{$status->repeat['number']}"
                    . ($status->repeat['and_later'] ? ' and later' : '')
                    . " of {$status->repeat['of']} on the same click. Keep sending the {$status->repeat['of']} status; do not send this one.";
            }
            $statuses[] = $row;
        }

        $resolves = static fn(string $value): ?string => $conversions->resolveStatus($value);
        $shortUrls = [];
        if ($resolves('reg') !== null) {
            $shortUrls[] = [
                'url' => $base . '/join?ref={clickid_macro}' . $key,
                'status' => $resolves('reg'),
                'note' => 'Fixed status: always records reg with payout 0. Any status= is ignored.',
            ];
        }
        if ($resolves('dep') !== null) {
            $redep = $resolves('redep');
            $shortUrls[] = [
                'url' => $base . '/fund?ref={clickid_macro}&sum={payout_macro}&order={transaction_id_macro}' . $key,
                'status' => $resolves('dep'),
                'note' => 'Fixed status: records dep (USD); order is the transaction ID. Any status= is ignored.'
                    . ($redep !== null && $redep !== $resolves('dep') ? " Repeat deposits of a click go to {$redep}." : ''),
            ];
        }

        return JsonResponse::ok([
            'summary' => 'One click = one clickid. Pass {clickid} to the partner in the offer link, '
                . 'the partner sends it back in a postback with a status. Any status from this campaign catalog '
                . '(name or alias) is accepted at /api/postback.php; /join and /fund are shortcuts with a fixed status.',
            'trackerHosts' => $hosts,
            'offerLink' => [
                'macro' => '{clickid}',
                'example' => 'https://offer.example/?sub1={clickid}',
                'note' => 'Put {clickid} into the partner parameter that the partner returns in its postback (sub1, subid, aff_sub, click_id...).',
            ],
            'postbackUrl' => $url('{status_macro}', true),
            'methods' => ['GET', 'POST (form)'],
            'parameters' => [
                ['name' => 'clickid', 'required' => true, 'description' => 'The {clickid} the tracker put into the offer link (the partner macro that returns it).'],
                ['name' => 'status', 'required' => true, 'description' => 'Status name or alias from "statuses" below, case-insensitive. Unknown values are rejected.'],
                ['name' => 'payout', 'required' => false, 'description' => 'Amount of this conversion, non-negative number. Default 0.'],
                ['name' => 'currency', 'required' => false, 'description' => 'Three-letter code, converted to USD. Default USD.'],
                ['name' => implode(' | ', $conversions->transactionIdParameters), 'required' => false, 'description' => 'Transaction ID: the same value is accepted only once. Required for a paid repeat of a status while deduplication is on.'],
                ['name' => 'pbkey', 'required' => $pbkeyRequired, 'description' => $pbkeyRequired ? 'Postback key from campaign settings (postback.pbkey.keys).' : 'Not required: key protection is off.'],
            ],
            'statuses' => $statuses,
            'statusSettings' => [
                'revenue' => 'false: payout is recorded and shown in its own status column, but is not added to revenue (deposit attempts).',
                'sets_click_status' => 'false: the event is recorded and counted but does not become the click\'s status (informational events).',
                'counting' => 'Statistics count every status independently: Lead, Purchase and status columns count clicks that ever received the status, so later events never remove earlier ones.',
            ],
            'perClickModes' => [
                'once' => 'One conversion of the status per click; any repeat answers 409 status_limit.',
                'paid_repeats' => 'A repeat needs payout > 0 and a new transaction ID (default).',
                'unlimited' => 'Every postback is recorded, even without payout (deposit attempts).',
            ],
            'shortUrls' => $shortUrls,
            'responses' => [
                ['http' => 200, 'code' => 'accepted', 'meaning' => 'Recorded. "status" in the answer is the status it was recorded with (Dep2 for a 2nd Dep).'],
                ['http' => 404, 'code' => 'click_not_found', 'meaning' => 'No such clickid: wrong partner macro or a test postback without a real click.'],
                ['http' => 422, 'code' => 'unknown_status', 'meaning' => 'Status is not in the catalog: add it or an alias (POST /campaigns/{id}/conversion-statuses).'],
                ['http' => 409, 'code' => 'duplicate_tid', 'meaning' => 'This transaction ID was already recorded.'],
                ['http' => 409, 'code' => 'duplicate_status', 'meaning' => 'The click already has this status and the repeat has no payout.'],
                ['http' => 409, 'code' => 'tid_required', 'meaning' => 'A paid repeat needs a new transaction ID.'],
                ['http' => 409, 'code' => 'status_limit', 'meaning' => 'The status is "once" per click.'],
                ['http' => 422, 'code' => 'invalid_payout / invalid_currency', 'meaning' => 'Payout must be a number, currency a three-letter code.'],
                ['http' => 403, 'code' => 'invalid_pbkey', 'meaning' => 'Wrong or missing pbkey (shown as 404 unless debug mode is on).'],
            ],
            'outgoingPostbackMacros' => ['{clickid}', '{userid}', '{domain}', '{status}', '{payout}', '{currency}', '{c.<click parameter>}'],
            'test' => 'Make a real click through the campaign, take its clickid from the click log (GET /campaigns/{id}/clicks) and open the postback URL with it. Partner "test postbacks" carry no real clickid and answer click_not_found.',
            'docs' => 'docs/ru/postback-guide.md (docs/en/postback-guide.md)',
        ]);
    }

    /** @return list<array{name:string,aliases:list<string>,repeat?:array}> */
    private function readStatusCatalog(int $id): array
    {
        $settings = $this->context->db->get_campaign_settings($id);
        $conversions = \ConversionSettings::fromArray(is_array($settings['conversions'] ?? null) ? $settings['conversions'] : []);
        return array_map(
            static fn(\ConversionStatus $status): array => $status->jsonSerialize(),
            $conversions->statuses
        );
    }

    /**
     * @param list<array{name:string}> $catalog
     * @return array<string,mixed>|int|null the row, or its index when $wantIndex
     */
    private static function findStatus(array $catalog, string $name, bool $wantIndex = false): array|int|null
    {
        foreach ($catalog as $index => $status) {
            if (strcasecmp($status['name'], trim($name)) === 0) {
                return $wantIndex ? $index : $status;
            }
        }
        return null;
    }

    /** @param array<string,mixed>|null $status */
    private static function presentStatus(?array $status): array
    {
        $status ??= [];
        $name = (string)($status['name'] ?? '');
        return [
            'name' => $name,
            'aliases' => array_values((array)($status['aliases'] ?? [])),
            'builtIn' => in_array($name, \ConversionStatus::BUILT_INS, true),
            'repeat' => $status['repeat'] ?? null,
            'per_click' => (string)($status['per_click'] ?? \ConversionStatus::DEFAULT_PER_CLICK),
            'revenue' => ($status['revenue'] ?? true) !== false,
            'sets_click_status' => ($status['sets_click_status'] ?? true) !== false,
        ];
    }

    /** @param array<string,mixed> $body */
    private static function readPerClick(array $body): string
    {
        try {
            return \ConversionStatus::parsePerClick($body['per_click']);
        } catch (\InvalidArgumentException $exception) {
            throw ApiException::validation($exception->getMessage(), ['field' => 'per_click']);
        }
    }

    /** @param array<string,mixed> $body @return list<string> */
    private static function readAliases(array $body): array
    {
        $aliases = $body['aliases'] ?? [];
        if (is_string($aliases)) {
            $aliases = explode(',', $aliases);
        }
        if (!is_array($aliases) || !array_is_list($aliases)) {
            throw ApiException::validation("'aliases' must be a list of strings.");
        }
        $result = [];
        foreach ($aliases as $alias) {
            if (!is_string($alias) || mb_strlen($alias) > 64 || preg_match('/[\x00-\x1F\x7F]/', $alias) === 1) {
                throw ApiException::validation("'aliases' must be strings of at most 64 characters.");
            }
            if (trim($alias) !== '') {
                $result[] = trim($alias);
            }
        }
        return $result;
    }

    private static function readRepeat(mixed $repeat): array
    {
        if (!is_array($repeat) || array_is_list($repeat)) {
            throw ApiException::validation("'repeat' must be an object with 'of', 'number' and optional 'and_later', or null.");
        }
        Input::rejectUnknown($repeat, ['of', 'number', 'and_later']);
        return [
            'of' => trim((string)Input::string($repeat, 'of', 64, true)),
            'number' => (int)Input::int($repeat, 'number', 2, \ConversionStatus::MAX_REPEAT_NUMBER, null, true),
            'and_later' => Input::bool($repeat, 'and_later'),
        ];
    }

    /**
     * Where a conversion status is referenced, so a client can tell whether it is safe to remove.
     *
     * @param array<string, string> $params
     */
    public function statusUsage(Request $request, array $params): JsonResponse
    {
        $campaign = $this->campaigns->require((int)$params['id']);
        $status = trim($params['status']);
        if ($status === '' || mb_strlen($status) > 64) {
            throw ApiException::validation('Status name must be 1-64 characters.');
        }
        $settings = $campaign['settings'];
        $matches = static fn(mixed $value): bool => is_string($value) && strcasecmp($value, $status) === 0;

        $usages = [];
        if ($matches($settings['conversions']['form']['status'] ?? null)) {
            $usages[] = ['type' => 'form_conversion'];
        }
        foreach ((array)($settings['postback']['s2s'] ?? []) as $index => $postback) {
            if (array_filter((array)($postback['statuses'] ?? []), $matches) !== []) {
                $usages[] = ['type' => 's2s_postback', 'index' => $index];
            }
        }
        foreach ((array)($settings['statistics']['tables'] ?? []) as $table) {
            foreach ((array)($table['columns'] ?? []) as $column) {
                if (is_array($column) && !empty($column['status_metric']) && $matches($column['status'] ?? null)) {
                    $usages[] = ['type' => 'statistics_table', 'name' => (string)($table['name'] ?? '')];
                    break;
                }
            }
        }
        foreach ((array)($settings['black']['flows'] ?? []) as $flow) {
            if (self::flowCapUsesStatus($flow['filters'] ?? [], $matches)) {
                $usages[] = ['type' => 'flow_cap', 'flow' => (string)($flow['name'] ?? '')];
            }
        }

        $db = $this->context->db;
        return JsonResponse::ok([
            'status' => $status,
            'usages' => $usages,
            'conversionHistoryRows' => $db->get_conversion_status_history_count($campaign['id'], $status),
            'clicksWithCurrentStatus' => $db->get_current_status_click_count($campaign['id'], $status),
        ]);
    }

    /**
     * Merges a settings patch into the campaign and saves it.
     *
     * Objects are merged key by key, lists are replaced as a whole — the same
     * rule the admin panel applies when it submits the editor form.
     *
     * @param array<string, mixed> $input
     */
    private function applySettings(int $id, array $input): void
    {
        $db = $this->context->db;
        $current = $db->get_campaign_settings($id);
        $this->assertKnownSettings($id, $input, $current);

        if (is_array($input['uniqueness'] ?? null) && is_array($current['uniqueness'] ?? null)) {
            $input['uniqueness'] = mergeSettingsRecursive($current['uniqueness'], $input['uniqueness']);
        }
        if (array_intersect(self::CROSS_VALIDATED_SECTIONS, array_keys($input)) !== []) {
            // These three reference each other (postbacks name statuses and events),
            // so they are always validated together and in full.
            foreach (self::CROSS_VALIDATED_SECTIONS as $section) {
                if (!is_array($current[$section] ?? null)) {
                    continue;
                }
                $input[$section] = array_key_exists($section, $input)
                    ? mergeSettingsRecursive($current[$section], $input[$section])
                    : $current[$section];
            }
        }

        $error = normalize_uniqueness_input($input)
            ?? normalize_event_input($input)
            ?? normalize_conversion_input($input)
            ?? normalize_postback_input($input)
            ?? normalize_flow_input($input, $current);
        if ($error !== null) {
            throw ApiException::validation($error);
        }

        $merged = mergeSettingsRecursive($current, $input);
        if (empty($merged['uniqueness']['enabled'])) {
            $affectedFlows = find_uniqueness_rule_flows((array)($merged['black']['flows'] ?? []));
            if ($affectedFlows !== []) {
                throw ApiException::validation(
                    'Remove uniqueness rules before disabling uniqueness counting.',
                    ['flows' => $affectedFlows]
                );
            }
        }

        $this->assertFoldersExist($input, $merged);

        // Refuse settings the tracker itself could not load — unless the campaign
        // is already in that state, in which case the patch cannot make it worse.
        $loadError = Campaigns::loadError($id, $merged);
        if ($loadError !== null && Campaigns::loadError($id, $current) === null) {
            // Keep the reason, drop the server file path PHP appends to type errors.
            $reason = (string)preg_replace('/,? called in .*$/s', '', $loadError);
            throw ApiException::validation('Settings are structurally invalid: ' . $reason);
        }

        try {
            $saved = $db->save_campaign_settings($id, $merged);
        } catch (CampaignDomainException $exception) {
            // Raised for malformed domains and aliases as well as for clashes with other campaigns.
            throw new ApiException(422, 'domain_rejected', $exception->getMessage());
        }
        if (!$saved) {
            throw new RuntimeException("Tracker refused to save campaign {$id} settings");
        }
    }

    /**
     * The admin panel only lets you pick uploaded folders; an API client can type
     * any name, and a flow pointing at a missing folder would break live traffic.
     * Only the sections present in the patch are checked.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $merged
     */
    private function assertFoldersExist(array $input, array $merged): void
    {
        $missing = [];
        if (isset($input['black']['flows'])) {
            foreach ((array)($merged['black']['flows'] ?? []) as $flow) {
                foreach ((array)($flow['steps'] ?? []) as $step) {
                    if (($step['action'] ?? '') !== 'folder') {
                        continue;
                    }
                    foreach ((array)($step['folders'] ?? []) as $folder) {
                        $name = (string)($folder['name'] ?? '');
                        if (!$this->cacheFolderExists('landings', $name)) {
                            $missing[] = "landing '{$name}' (flow '" . (string)($flow['name'] ?? '') . "')";
                        }
                    }
                }
            }
        }
        if (isset($input['white']) && ($merged['white']['action'] ?? '') === 'folder') {
            foreach ((array)($merged['white']['folders'] ?? []) as $name) {
                if (!is_string($name) || !$this->cacheFolderExists('whites', $name)) {
                    $missing[] = "safe page '" . (is_string($name) ? $name : '?') . "'";
                }
            }
        }
        if ($missing !== []) {
            throw ApiException::validation(
                'Unknown folders: ' . implode(', ', array_unique($missing)) . '. Upload them first (see /files).',
                ['missingFolders' => array_values(array_unique($missing))]
            );
        }
    }

    private function cacheFolderExists(string $area, string $name): bool
    {
        if (preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,63}$/', $name) !== 1) {
            return false;
        }
        return is_dir($this->context->trackerRoot . '/' . get_cache_path($area) . '/' . $name);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $current
     */
    private function assertKnownSettings(int $id, array $input, array $current): void
    {
        $defaults = json_decode((string)file_get_contents($this->context->trackerRoot . '/db/default.json'), true);
        $known = array_keys((is_array($defaults) ? $defaults : []) + $current);
        Input::rejectUnknown($input, array_map('strval', $known));

        if (array_key_exists('domains', $input)) {
            if (!is_array($input['domains']) || !array_is_list($input['domains'])) {
                throw Input::invalid('domains', 'must be a list of domain names');
            }
            Input::stringList($input, 'domains', 500, 255);
        }
        if (array_key_exists('alias', $input)) {
            Input::string($input, 'alias', 64);
        }
        if (array_key_exists('apikey', $input)) {
            $apiKey = Input::string($input, 'apikey', 128, true);
            if (preg_match('/^[A-Za-z0-9_-]{16,128}$/', (string)$apiKey) !== 1) {
                throw Input::invalid('apikey', 'must be 16-128 characters: letters, digits, hyphen, underscore');
            }
            $owner = $this->context->db->get_campaign_by_apikey((string)$apiKey);
            if ($owner !== [] && (int)$owner['id'] !== $id) {
                throw ApiException::conflict('This API key is already used by another campaign.');
            }
        }
        if (array_key_exists('statistics', $input)) {
            if (!is_array($input['statistics'])) {
                throw Input::invalid('statistics', 'must be an object');
            }
            // Table and column layouts have dedicated, validated endpoints.
            Input::rejectUnknown($input['statistics'], ['timezone']);
            $timezone = Input::string($input['statistics'], 'timezone', 64, true);
            if (!in_array($timezone, timezone_identifiers_list(), true)) {
                throw Input::invalid('statistics.timezone', 'must be a valid IANA timezone');
            }
        }
    }

    /** A random key in the same UUID-like shape the tracker uses, from a CSPRNG. */
    private static function generateApiKey(): string
    {
        $hex = strtoupper(bin2hex(random_bytes(16)));
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    /** @param array<string, mixed> $body */
    private static function readName(array $body): string
    {
        return trim((string)Input::string($body, 'name', 255, true));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>|null
     */
    private static function readSettings(array $body): ?array
    {
        if (!array_key_exists('settings', $body) || $body['settings'] === null) {
            return null;
        }
        $settings = $body['settings'];
        if (!is_array($settings) || $settings === [] || array_is_list($settings)) {
            throw Input::invalid('settings', 'must be a non-empty object');
        }
        return $settings;
    }

    private static function flowCapUsesStatus(mixed $node, callable $matches): bool
    {
        if (!is_array($node)) {
            return false;
        }
        if (in_array($node['id'] ?? '', ['conversion_cap_campaign', 'conversion_cap_flow'], true)) {
            $statuses = is_array($node['value'] ?? null) ? (array)($node['value']['statuses'] ?? []) : [];
            if (array_filter($statuses, $matches) !== []) {
                return true;
            }
        }
        foreach ($node as $child) {
            if (is_array($child) && self::flowCapUsesStatus($child, $matches)) {
                return true;
            }
        }
        return false;
    }
}
