<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Controller;

use AvailableColumns;
use Db;
use ReflectionClassConstant;
use RuntimeException;
use GreenTds\ManagementApi\Context;
use GreenTds\ManagementApi\Http\ApiException;
use GreenTds\ManagementApi\Http\JsonResponse;
use GreenTds\ManagementApi\Http\Request;
use GreenTds\ManagementApi\Support\Campaigns;
use GreenTds\ManagementApi\Support\DateRange;
use GreenTds\ManagementApi\Support\Filters;
use GreenTds\ManagementApi\Support\Input;

/**
 * Statistics: ad-hoc reports, saved report tables and the campaigns dashboard.
 */
final class StatisticsController
{
    private const MAX_COLUMNS = 80;
    private const MAX_GROUP_LEVELS = 6;
    /** Columns the dashboard query exposes for filtering (see Db::get_campaigns). */
    private const DASHBOARD_FILTER_FIELDS = [
        'country', 'lang', 'os', 'osver', 'brand', 'model', 'device', 'isp',
        'client', 'clientver', 'flow', 'step', 'path', 'status',
    ];
    private const TABLE_FIELDS = ['name', 'columns', 'groupBy', 'filters', 'orderBy', 'mvt'];

    private readonly Campaigns $campaigns;

    public function __construct(private readonly Context $context)
    {
        $this->campaigns = new Campaigns($context->db);
    }

    /**
     * Runs a report described entirely by the request.
     *
     * @param array<string, string> $params
     */
    public function query(Request $request, array $params): JsonResponse
    {
        $campaign = $this->campaigns->require((int)$params['id']);
        $body = $request->json();
        Input::rejectUnknown($body, ['from', 'to', 'timezone', 'columns', 'groupBy', 'filters', 'orderBy', 'mvt']);

        $definition = $this->readDefinition($body, $campaign);
        $range = DateRange::fromInput($body, self::campaignTimezone($campaign['settings']));
        return $this->run($campaign['id'], $definition, $range);
    }

    /** @param array<string, string> $params */
    public function tables(Request $request, array $params): JsonResponse
    {
        $campaign = $this->campaigns->require((int)$params['id']);
        return JsonResponse::ok(array_map(self::presentTable(...), self::storedTables($campaign['settings'])));
    }

    /** @param array<string, string> $params */
    public function createTable(Request $request, array $params): JsonResponse
    {
        $campaign = $this->campaigns->require((int)$params['id']);
        $body = $request->json();
        Input::rejectUnknown($body, self::TABLE_FIELDS);
        $name = self::readTableName($body);
        if (self::findTable($campaign['settings'], $name) !== null) {
            throw ApiException::conflict("Statistics table '{$name}' already exists.");
        }

        $definition = $this->readDefinition($body, $campaign);
        $this->saveTable($campaign['id'], $name, $name, $definition);
        return JsonResponse::created(self::presentTable(
            self::requireTable($this->campaigns->require($campaign['id'])['settings'], $name)
        ));
    }

    /** @param array<string, string> $params */
    public function updateTable(Request $request, array $params): JsonResponse
    {
        $campaign = $this->campaigns->require((int)$params['id']);
        self::requireTable($campaign['settings'], $params['name']);

        $body = $request->json();
        Input::rejectUnknown($body, self::TABLE_FIELDS);
        $newName = array_key_exists('name', $body) ? self::readTableName($body) : $params['name'];
        if ($newName !== $params['name'] && self::findTable($campaign['settings'], $newName) !== null) {
            throw ApiException::conflict("Statistics table '{$newName}' already exists.");
        }

        $definition = $this->readDefinition($body, $campaign);
        $this->saveTable($campaign['id'], $params['name'], $newName, $definition);
        return JsonResponse::ok(self::presentTable(
            self::requireTable($this->campaigns->require($campaign['id'])['settings'], $newName)
        ));
    }

    /** @param array<string, string> $params */
    public function deleteTable(Request $request, array $params): JsonResponse
    {
        $campaign = $this->campaigns->require((int)$params['id']);
        self::requireTable($campaign['settings'], $params['name']);
        if (!delete_stats_table($campaign['id'], $params['name'])) {
            throw new RuntimeException("Tracker refused to delete statistics table '{$params['name']}'");
        }
        return JsonResponse::noContent();
    }

    /**
     * Copies a saved table to other campaigns, replacing same-named tables there.
     *
     * @param array<string, string> $params
     */
    public function shareTable(Request $request, array $params): JsonResponse
    {
        $campaign = $this->campaigns->require((int)$params['id']);
        self::requireTable($campaign['settings'], $params['name']);

        $body = $request->json();
        Input::rejectUnknown($body, ['targetCampaignIds']);
        $targets = $body['targetCampaignIds'] ?? null;
        if (!is_array($targets) || !array_is_list($targets) || $targets === [] || count($targets) > 500) {
            throw Input::invalid('targetCampaignIds', 'must be a non-empty list of campaign ids');
        }
        $known = $this->campaigns->names();
        $targetIds = [];
        foreach ($targets as $target) {
            if (!is_int($target) || !isset($known[$target])) {
                throw Input::invalid('targetCampaignIds', 'contains an unknown campaign id');
            }
            if ($target !== $campaign['id']) {
                $targetIds[$target] = $target;
            }
        }

        $copied = share_stats_table($campaign['id'], $params['name'], array_values($targetIds));
        if ($copied === false) {
            throw new RuntimeException("Tracker refused to share statistics table '{$params['name']}'");
        }
        return JsonResponse::ok(['copiedTo' => $copied]);
    }

    /**
     * Runs a saved table for a period.
     *
     * @param array<string, string> $params
     */
    public function tableData(Request $request, array $params): JsonResponse
    {
        $campaign = $this->campaigns->require((int)$params['id']);
        $table = self::requireTable($campaign['settings'], $params['name']);
        $query = $request->query();

        $columns = array_values(array_filter(
            (array)($table['columns'] ?? []),
            static fn(mixed $column): bool => (is_array($column) ? ($column['field'] ?? '') : $column) !== 'group'
        ));
        $definition = [
            'columns' => $columns,
            'groupBy' => array_values((array)($table['groupby'] ?? [])),
            'filters' => (array)($table['filters'] ?? []),
            'orderBy' => array_values((array)($table['orderby'] ?? [])),
            'mvt' => normalize_stats_mvt_config((array)($table['mvt'] ?? []), $campaign['settings']),
        ];
        $range = DateRange::fromInput($query, self::campaignTimezone($campaign['settings']));
        return $this->run($campaign['id'], $definition, $range);
    }

    /** The dashboard: one row of totals per campaign. */
    public function dashboard(Request $request): JsonResponse
    {
        $query = $request->query();
        $common = $this->context->db->get_common_settings();

        $available = AvailableColumns::get_columns_for_type('stats');
        $columns = Input::stringList($query, 'columns', self::MAX_COLUMNS, 64);
        if ($columns === []) {
            $columns = array_values(array_intersect(
                array_column((array)($common['statistics']['table'] ?? []), 'field'),
                $available
            ));
        }
        $unknown = array_values(array_diff($columns, $available));
        if ($unknown !== []) {
            throw ApiException::validation('Unknown columns: ' . implode(', ', $unknown) . '.', ['allowed' => $available]);
        }

        $filters = Filters::normalize(Input::structure($query, 'filters'), self::DASHBOARD_FILTER_FIELDS);
        $range = DateRange::fromInput($query, $this->context->commonTimezone());
        $rows = $this->context->db->get_campaigns($range->start, $range->end, $columns, $filters);

        return JsonResponse::ok($rows, $range->toArray() + ['columns' => $columns]);
    }

    /**
     * @param array<string, mixed> $definition a report definition as returned by readDefinition()
     */
    private function run(int $campaignId, array $definition, DateRange $range): JsonResponse
    {
        $tree = $this->context->db->get_statistics(
            $definition['columns'],
            $definition['groupBy'],
            $campaignId,
            (string)$range->start,
            (string)$range->end,
            $range->timezone,
            $definition['filters'],
            $definition['orderBy'],
            $definition['mvt'],
        );

        // The tracker hangs grand totals on the first row for its own grid; give them a place of their own.
        $totals = null;
        if (isset($tree[0]['_stats_totals']) && is_array($tree[0]['_stats_totals'])) {
            $totals = $tree[0]['_stats_totals'];
            unset($tree[0]['_stats_totals']);
        }

        return JsonResponse::ok(
            ['rows' => self::renameChildren($tree), 'totals' => $totals],
            $range->toArray() + ['groupBy' => $definition['groupBy']]
        );
    }

    /**
     * @param array<string, mixed> $body
     * @param array{id: int, name: string, settings: array<string, mixed>} $campaign
     * @return array{columns: list<mixed>, groupBy: list<string>, filters: array<string, mixed>,
     *     orderBy: list<array<string, string>>, mvt: array<string, mixed>}
     */
    private function readDefinition(array $body, array $campaign): array
    {
        $columns = $this->readColumns($body['columns'] ?? null, $campaign);
        $selectedFields = array_map(
            static fn(mixed $column): string => is_array($column) ? (string)$column['field'] : (string)$column,
            $columns
        );

        $mvt = [];
        if (isset($body['mvt']) && $body['mvt'] !== []) {
            if (!is_array($body['mvt']) || array_is_list($body['mvt'])) {
                throw Input::invalid('mvt', 'must be an object with flow, step, landing and tests');
            }
            $mvt = normalize_stats_mvt_config($body['mvt'], $campaign['settings']);
            if ($mvt === []) {
                throw Input::invalid('mvt', 'does not match any multivariate test configured in this campaign');
            }
        }

        $dimensions = AvailableColumns::get_columns_for_type('groupby');
        $groupBy = Input::stringList($body, 'groupBy', self::MAX_GROUP_LEVELS, 80);
        foreach ($groupBy as $dimension) {
            $known = in_array($dimension, $dimensions, true)
                || preg_match('/^param\.[A-Za-z0-9_]{1,64}$/', $dimension) === 1
                || ($dimension === 'mvt' && $mvt !== []);
            if (!$known) {
                throw ApiException::validation(
                    "Cannot group by '{$dimension}'.",
                    ['field' => 'groupBy', 'allowed' => array_merge($dimensions, ['param.<name>', 'mvt (with an mvt selection)'])]
                );
            }
        }
        if (count($groupBy) !== count(array_unique($groupBy))) {
            throw Input::invalid('groupBy', 'must not repeat a dimension');
        }

        $orderBy = [];
        $rawOrder = $body['orderBy'] ?? [];
        if (!is_array($rawOrder) || !array_is_list($rawOrder) || count($rawOrder) > 10) {
            throw Input::invalid('orderBy', 'must be a list of at most 10 {field, dir} objects');
        }
        foreach ($rawOrder as $index => $rule) {
            if (!is_array($rule)) {
                throw Input::invalid("orderBy[{$index}]", 'must be an object');
            }
            Input::rejectUnknown($rule, ['field', 'dir']);
            $field = Input::string($rule, 'field', 80, true);
            if ($field !== 'group' && !in_array($field, $selectedFields, true)) {
                throw Input::invalid("orderBy[{$index}].field", "must be 'group' or one of the requested columns");
            }
            $orderBy[] = ['field' => (string)$field, 'dir' => (string)Input::enum($rule, 'dir', ['asc', 'desc'], 'asc')];
        }

        return [
            'columns' => $columns,
            'groupBy' => $groupBy,
            'filters' => Filters::normalize($body['filters'] ?? null, self::statsFilterFields()),
            'orderBy' => $orderBy,
            'mvt' => $mvt,
        ];
    }

    /**
     * @param array{id: int, name: string, settings: array<string, mixed>} $campaign
     * @return list<mixed> strings for built-in metrics, objects for custom / status / titled columns
     */
    private function readColumns(mixed $raw, array $campaign): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            throw Input::invalid('columns', 'must be a non-empty list');
        }
        if (count($raw) > self::MAX_COLUMNS) {
            throw Input::invalid('columns', 'must contain at most ' . self::MAX_COLUMNS . ' columns');
        }

        $available = self::availableColumnFields($campaign);
        $statusNames = array_map('strtolower', Campaigns::model($campaign['id'], $campaign['settings'])->conversions->statusNames());
        $columns = [];
        $seen = [];
        foreach ($raw as $index => $column) {
            $path = "columns[{$index}]";
            if (is_string($column)) {
                $column = ['field' => $column];
            }
            if (!is_array($column) || !is_string($column['field'] ?? null)) {
                throw Input::invalid($path, 'must be a column name or an object with a "field"');
            }
            $field = $column['field'];
            if (isset($seen[$field])) {
                throw Input::invalid($path, "repeats column '{$field}'");
            }
            $seen[$field] = true;

            if (!empty($column['custom'])) {
                $normalized = Db::normalize_custom_metric_column($column);
                if ($normalized === null) {
                    throw Input::invalid($path, 'is not a valid custom column (needs field custom.<id>, title and a formula over known metrics)');
                }
                $columns[] = $normalized + ['custom' => true];
                continue;
            }
            if (!empty($column['status_metric'])) {
                $normalized = Db::normalize_status_metric_column($column);
                if ($normalized === null) {
                    throw Input::invalid($path, 'is not a valid status column (needs field status.<id>, title, status and calculation)');
                }
                if (!in_array(strtolower($normalized['status']), $statusNames, true)) {
                    throw Input::invalid($path, "refers to conversion status '{$normalized['status']}' that this campaign does not define");
                }
                $columns[] = $normalized + ['status_metric' => true];
                continue;
            }
            if (!in_array($field, $available, true)) {
                throw ApiException::validation(
                    "Unknown column '{$field}'.",
                    ['field' => $path, 'allowed' => $available]
                );
            }
            Input::rejectUnknown($column, ['field', 'title', 'width']);
            $title = Input::string($column, 'title', 120);
            $columns[] = $title === null || trim($title) === '' ? $field : ['field' => $field, 'title' => trim($title)];
        }
        return $columns;
    }

    /**
     * @param array<string, mixed> $definition a report definition as returned by readDefinition()
     */
    private function saveTable(int $campaignId, string $currentName, string $newName, array $definition): void
    {
        $normalizedColumns = [];
        $error = validate_stats_columns_config($definition['columns'], $normalizedColumns);
        if ($error !== null) {
            throw ApiException::validation($error);
        }
        $saved = save_stats_table($campaignId, $currentName, [
            'name' => $newName,
            'columns' => $normalizedColumns,
            'groupby' => $definition['groupBy'],
            'filters' => $definition['filters'],
            'orderby' => $definition['orderBy'],
            'mvt' => $definition['mvt'],
        ]);
        if (!$saved) {
            throw new RuntimeException("Tracker refused to save statistics table '{$newName}'");
        }
    }

    /**
     * @param array{id: int, name: string, settings: array<string, mixed>} $campaign
     * @return list<string>
     */
    public static function availableColumnFields(array $campaign): array
    {
        $fields = [];
        foreach (AvailableColumns::get_stats_columns_for_campaign(Campaigns::model($campaign['id'], $campaign['settings'])) as $column) {
            $fields[] = is_array($column) ? (string)$column['field'] : (string)$column;
        }
        return $fields;
    }

    /** @return list<string> */
    public static function statsFilterFields(): array
    {
        // Read the tracker's own list so the two can never drift apart.
        return array_values((array)(new ReflectionClassConstant(Db::class, 'FILTERABLE_FIELDS'))->getValue());
    }

    /** @param array<string, mixed> $settings */
    private static function campaignTimezone(array $settings): string
    {
        $timezone = (string)($settings['statistics']['timezone'] ?? 'UTC');
        return in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'UTC';
    }

    /**
     * @param array<string, mixed> $settings
     * @return list<array<string, mixed>>
     */
    private static function storedTables(array $settings): array
    {
        return array_values(array_filter((array)($settings['statistics']['tables'] ?? []), 'is_array'));
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>|null
     */
    private static function findTable(array $settings, string $name): ?array
    {
        foreach (self::storedTables($settings) as $table) {
            if (($table['name'] ?? null) === $name) {
                return $table;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function requireTable(array $settings, string $name): array
    {
        return self::findTable($settings, $name)
            ?? throw ApiException::notFound("Statistics table '{$name}' does not exist in this campaign.");
    }

    /**
     * @param array<string, mixed> $table
     * @return array<string, mixed>
     */
    private static function presentTable(array $table): array
    {
        // "group" and "width" only describe how the admin panel draws its grid.
        $columns = [];
        foreach ((array)($table['columns'] ?? []) as $column) {
            $column = is_array($column) ? $column : ['field' => (string)$column];
            if (($column['field'] ?? '') === 'group') {
                continue;
            }
            unset($column['width']);
            $columns[] = $column;
        }
        return [
            'name' => (string)($table['name'] ?? ''),
            'columns' => $columns,
            'groupBy' => array_values((array)($table['groupby'] ?? [])),
            'filters' => (array)($table['filters'] ?? []) ?: null,
            'orderBy' => array_values((array)($table['orderby'] ?? [])),
            'mvt' => (array)($table['mvt'] ?? []) ?: null,
        ];
    }

    /** @param array<string, mixed> $body */
    private static function readTableName(array $body): string
    {
        $name = trim((string)Input::string($body, 'name', 80, true));
        if (str_contains($name, '/') || str_contains($name, '\\')) {
            throw Input::invalid('name', 'must not contain slashes');
        }
        return $name;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function renameChildren(array $rows): array
    {
        foreach ($rows as &$row) {
            if (isset($row['_children']) && is_array($row['_children'])) {
                $row['children'] = self::renameChildren($row['_children']);
            }
            unset($row['_children']);
        }
        unset($row);
        return array_values($rows);
    }
}
