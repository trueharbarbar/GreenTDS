<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Controller;

use AvailableColumns;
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
 * Click logs: allowed, blocked, leads and trafficback, plus the column
 * layouts the admin panel stores for those tables.
 */
final class ClickController
{
    public const CAMPAIGN_VIEWS = ['allowed', 'blocked', 'leads'];
    public const MAX_PAGE_SIZE = 5000;

    /** Mirrors the whitelist in Db::get_clicks_paginated. */
    public const SORT_FIELDS = [
        'id', 'time', 'ip', 'country', 'lang', 'os', 'osver', 'client', 'clientver', 'device', 'brand',
        'model', 'isp', 'ua', 'userid', 'clickid', 'flow', 'path', 'step', 'status', 'payout', 'reason',
    ];

    /** Mirrors the per-table filter whitelist in Db::get_clicks_paginated. */
    public const FILTER_FIELDS = [
        'allowed' => ['country', 'lang', 'os', 'osver', 'brand', 'model', 'device', 'isp', 'client', 'clientver', 'flow', 'step', 'path', 'status'],
        'leads' => ['country', 'lang', 'os', 'osver', 'brand', 'model', 'device', 'isp', 'client', 'clientver', 'flow', 'step', 'path', 'status'],
        'blocked' => ['country', 'lang', 'os', 'osver', 'brand', 'model', 'device', 'isp', 'client', 'clientver', 'reason'],
        'trafficback' => ['country', 'lang', 'os', 'osver', 'brand', 'model', 'device', 'isp', 'client', 'clientver'],
    ];

    /** Columns that exist only on some click tables. */
    private const VIEW_ONLY_SORT_FIELDS = [
        'reason' => ['blocked'],
        'userid' => ['allowed', 'leads'],
        'clickid' => ['allowed', 'leads'],
        'flow' => ['allowed', 'leads'],
        'path' => ['allowed', 'leads'],
        'step' => ['allowed', 'leads'],
        'status' => ['allowed', 'leads'],
        'payout' => ['allowed', 'leads'],
    ];

    private readonly Campaigns $campaigns;

    public function __construct(private readonly Context $context)
    {
        $this->campaigns = new Campaigns($context->db);
    }

    /** @param array<string, string> $params */
    public function campaignClicks(Request $request, array $params): JsonResponse
    {
        $campaign = $this->campaigns->require((int)$params['id']);
        $query = $request->query();
        $view = (string)Input::enum($query, 'view', self::CAMPAIGN_VIEWS, 'allowed');
        $timezone = (string)($campaign['settings']['statistics']['timezone'] ?? 'UTC');
        return $this->page($view, $campaign['id'], $query, $timezone);
    }

    public function trafficback(Request $request): JsonResponse
    {
        return $this->page('trafficback', null, $request->query(), $this->context->commonTimezone());
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): JsonResponse
    {
        $clickId = $params['clickId'];
        if (preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $clickId) !== 1) {
            throw ApiException::validation('Malformed click id.');
        }
        $click = $this->context->db->get_click_by_clickid($clickId);
        if ($click === []) {
            throw ApiException::notFound("Click '{$clickId}' does not exist.");
        }
        return JsonResponse::ok($click);
    }

    /**
     * Column layouts and default filters the admin panel uses for a campaign's click tables.
     *
     * @param array<string, string> $params
     */
    public function layouts(Request $request, array $params): JsonResponse
    {
        $statistics = (array)($this->campaigns->require((int)$params['id'])['settings']['statistics'] ?? []);
        $layouts = [];
        foreach (self::CAMPAIGN_VIEWS as $view) {
            $layouts[$view] = [
                'columns' => array_values((array)($statistics[$view] ?? [])),
                'filters' => (array)($statistics[$view . 'Filters'] ?? []) ?: null,
            ];
        }
        return JsonResponse::ok($layouts);
    }

    /** @param array<string, string> $params */
    public function updateLayout(Request $request, array $params): JsonResponse
    {
        $campaign = $this->campaigns->require((int)$params['id']);
        $view = $params['view'];
        if (!in_array($view, self::CAMPAIGN_VIEWS, true)) {
            throw ApiException::notFound("Unknown click view '{$view}'.");
        }
        [$columns, $filters] = self::readLayout($request->json(), $view);
        self::saveLayout($view, $campaign['id'], $columns, $filters);
        return $this->layouts($request, $params);
    }

    /**
     * Reads and validates a {columns, filters} layout for one click table.
     *
     * @param array<string, mixed> $body
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    public static function readLayout(array $body, string $view): array
    {
        Input::rejectUnknown($body, ['columns', 'filters']);
        $available = AvailableColumns::get_columns_for_type($view);
        $columns = Input::stringList($body, 'columns', 100, 80);
        if ($columns === []) {
            throw Input::invalid('columns', 'must be a non-empty list');
        }
        foreach ($columns as $column) {
            if (!in_array($column, $available, true) && preg_match('/^param\.[A-Za-z0-9_]{1,64}$/', $column) !== 1) {
                throw ApiException::validation(
                    "Unknown column '{$column}'.",
                    ['field' => 'columns', 'allowed' => array_merge($available, ['param.<name>'])]
                );
            }
        }
        return [$columns, Filters::normalize($body['filters'] ?? null, self::FILTER_FIELDS[$view])];
    }

    /**
     * @param list<string> $columns
     * @param array<string, mixed> $filters
     */
    public static function saveLayout(string $view, ?int $campaignId, array $columns, array $filters): void
    {
        $merged = get_new_columns(get_current_columns_for_type($view, $campaignId), $columns);
        if (!save_columns_for_type($merged, $view, $campaignId) || !save_filters_for_type($filters, $view, $campaignId)) {
            throw new RuntimeException("Tracker refused to save the '{$view}' table layout");
        }
    }

    /** @param array<string, mixed> $query */
    private function page(string $view, ?int $campaignId, array $query, string $defaultTimezone): JsonResponse
    {
        $range = DateRange::fromInput($query, in_array($defaultTimezone, timezone_identifiers_list(), true) ? $defaultTimezone : 'UTC');
        $page = (int)Input::int($query, 'page', 1, 1000000, 1);
        $size = (int)Input::int($query, 'size', 1, self::MAX_PAGE_SIZE, 100);
        $direction = (string)Input::enum($query, 'dir', ['asc', 'desc'], 'desc');

        $sort = (string)Input::string($query, 'sort', 80, false, 'time');
        $isParamSort = preg_match('/^param\.[A-Za-z0-9_]{1,64}$/', $sort) === 1;
        $sortableHere = in_array($sort, self::SORT_FIELDS, true)
            && in_array($view, self::VIEW_ONLY_SORT_FIELDS[$sort] ?? [$view], true);
        if (!$isParamSort && !$sortableHere) {
            throw Input::invalid('sort', "is not sortable in the '{$view}' view");
        }

        $search = trim((string)Input::string($query, 'search', 128, false, ''));
        if ($search !== '' && !in_array($view, ['allowed', 'leads'], true)) {
            throw Input::invalid('search', "is available only in the 'allowed' and 'leads' views");
        }
        $filters = Filters::normalize(Input::structure($query, 'filters'), self::FILTER_FIELDS[$view]);

        $result = $this->context->db->get_clicks_paginated(
            $view,
            $range->start,
            $range->end,
            $campaignId,
            $page,
            $size,
            $sort,
            $direction,
            $filters,
            [],
            $search,
        );

        return JsonResponse::ok(
            array_values((array)($result['data'] ?? [])),
            $range->toArray() + ['view' => $view, 'page' => $page, 'size' => $size, 'lastPage' => (int)($result['last_page'] ?? 1)]
        );
    }
}
