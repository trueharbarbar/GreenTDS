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
        return JsonResponse::ok($this->campaigns->require((int)$params['id']));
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
