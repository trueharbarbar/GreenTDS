<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Controller;

use AvailableColumns;
use RuntimeException;
use GreenTds\ManagementApi\Context;
use GreenTds\ManagementApi\Http\JsonResponse;
use GreenTds\ManagementApi\Http\Request;
use GreenTds\ManagementApi\Kernel;
use GreenTds\ManagementApi\Security\Scopes;
use GreenTds\ManagementApi\Support\Campaigns;
use GreenTds\ManagementApi\Support\Filters;

/**
 * Self-description: who is calling, what the API offers, which report fields exist.
 */
final class MetaController
{
    public function __construct(
        private readonly Context $context,
        private readonly string $moduleDir,
    ) {
    }

    public function ping(): JsonResponse
    {
        return JsonResponse::ok(['status' => 'ok', 'version' => Kernel::VERSION, 'time' => time()]);
    }

    public function token(): JsonResponse
    {
        $principal = $this->context->principal;
        return JsonResponse::ok([
            'id' => $principal->tokenId,
            'name' => $principal->tokenName,
            'scopes' => $principal->scopes,
            'expiresAt' => $principal->expiresAt,
            'ip' => $principal->ip,
        ]);
    }

    public function scopes(): JsonResponse
    {
        return JsonResponse::ok(Scopes::catalogue());
    }

    public function openApi(): JsonResponse
    {
        $specification = json_decode((string)file_get_contents($this->moduleDir . '/openapi.json'), true);
        if (!is_array($specification)) {
            throw new RuntimeException('openapi.json is missing or invalid');
        }
        return new JsonResponse(200, $specification);
    }

    /** Fields accepted by the dashboard, click log and filter parameters. */
    public function reportFields(): JsonResponse
    {
        return JsonResponse::ok([
            'filterOperators' => Filters::OPERATORS,
            'dashboard' => [
                'columns' => AvailableColumns::get_columns_for_type('stats'),
                'filterFields' => ClickController::FILTER_FIELDS['allowed'],
            ],
            'statistics' => [
                'groupBy' => AvailableColumns::get_columns_for_type('groupby'),
                'filterFields' => StatisticsController::statsFilterFields(),
            ],
            'clicks' => [
                'views' => array_merge(ClickController::CAMPAIGN_VIEWS, ['trafficback']),
                'sortFields' => ClickController::SORT_FIELDS,
                'filterFields' => ClickController::FILTER_FIELDS,
                'maxPageSize' => ClickController::MAX_PAGE_SIZE,
                'layoutColumns' => [
                    'allowed' => AvailableColumns::get_columns_for_type('allowed'),
                    'blocked' => AvailableColumns::get_columns_for_type('blocked'),
                    'leads' => AvailableColumns::get_columns_for_type('leads'),
                    'trafficback' => AvailableColumns::get_columns_for_type('trafficback'),
                ],
            ],
            'customFields' => 'Any URL parameter captured with the click is addressable as "param.<name>" in filters, grouping and sorting.',
        ]);
    }

    /**
     * Statistics columns available for one campaign (depends on its events and statuses).
     *
     * @param array<string, string> $params
     */
    public function campaignReportFields(Request $request, array $params): JsonResponse
    {
        $campaign = (new Campaigns($this->context->db))->require((int)$params['id']);
        $model = Campaigns::model($campaign['id'], $campaign['settings']);
        return JsonResponse::ok([
            'columns' => array_map(
                static fn(mixed $column): array => is_array($column) ? $column : ['field' => (string)$column],
                AvailableColumns::get_stats_columns_for_campaign($model)
            ),
            'groupBy' => AvailableColumns::get_columns_for_type('groupby'),
            'filterFields' => StatisticsController::statsFilterFields(),
            'conversionStatuses' => $model->conversions->statusNames(),
            'timezone' => (string)($campaign['settings']['statistics']['timezone'] ?? 'UTC'),
        ]);
    }
}
