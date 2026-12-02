<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Controller;

use PluginRegistry;
use RuntimeException;
use SettingsConflictException;
use SettingsManager;
use SettingsValidationException;
use GreenTds\ManagementApi\Context;
use GreenTds\ManagementApi\Http\ApiException;
use GreenTds\ManagementApi\Http\JsonResponse;
use GreenTds\ManagementApi\Http\Request;
use GreenTds\ManagementApi\Support\Filters;
use GreenTds\ManagementApi\Support\Input;

/**
 * Common settings (trafficback, timezone, shared table layouts) and system
 * settings (admin access, paths, plugins).
 */
final class SettingsController
{
    /** API name => the tracker's table type. */
    private const COMMON_LAYOUTS = ['dashboard' => 'campaigns', 'trafficback' => 'trafficback'];

    public function __construct(private readonly Context $context)
    {
    }

    public function common(): JsonResponse
    {
        $settings = $this->context->db->get_common_settings();
        $statistics = (array)($settings['statistics'] ?? []);
        return JsonResponse::ok([
            'trafficBackUrl' => (string)($settings['trafficBackUrl'] ?? ''),
            'timezone' => (string)($statistics['timezone'] ?? 'UTC'),
            'layouts' => [
                'dashboard' => [
                    'columns' => array_values((array)($statistics['table'] ?? [])),
                    'filters' => (array)($statistics['campaignsFilters'] ?? []) ?: null,
                ],
                'trafficback' => [
                    'columns' => array_values((array)($statistics['trafficBack'] ?? [])),
                    'filters' => (array)($statistics['trafficBackFilters'] ?? []) ?: null,
                ],
            ],
        ]);
    }

    public function updateCommon(Request $request): JsonResponse
    {
        $body = $request->json();
        Input::rejectUnknown($body, ['trafficBackUrl', 'timezone', 'layouts']);
        if ($body === []) {
            throw ApiException::validation("Provide 'trafficBackUrl', 'timezone' and/or 'layouts'.");
        }

        // Validate everything before the first write so a bad field never leaves a partial update.
        $trafficBackUrl = null;
        if (array_key_exists('trafficBackUrl', $body)) {
            $trafficBackUrl = trim((string)Input::string($body, 'trafficBackUrl', 2048, true));
            if (preg_match('#^https?://[^\s]+$#i', $trafficBackUrl) !== 1) {
                throw Input::invalid('trafficBackUrl', 'must be an http:// or https:// URL');
            }
        }
        $timezone = null;
        if (array_key_exists('timezone', $body)) {
            $timezone = (string)Input::string($body, 'timezone', 64, true);
            if (!in_array($timezone, timezone_identifiers_list(), true)) {
                throw Input::invalid('timezone', 'must be a valid IANA timezone');
            }
        }
        $layouts = [];
        if (array_key_exists('layouts', $body)) {
            if (!is_array($body['layouts']) || array_is_list($body['layouts'])) {
                throw Input::invalid('layouts', 'must be an object');
            }
            Input::rejectUnknown($body['layouts'], array_keys(self::COMMON_LAYOUTS));
            foreach ($body['layouts'] as $name => $layout) {
                if (!is_array($layout)) {
                    throw Input::invalid("layouts.{$name}", 'must be an object');
                }
                $layouts[self::COMMON_LAYOUTS[$name]] = $name === 'dashboard'
                    ? self::readDashboardLayout($layout)
                    : ClickController::readLayout($layout, 'trafficback');
            }
        }

        $db = $this->context->db;
        if ($trafficBackUrl !== null || $timezone !== null) {
            $settings = $db->get_common_settings();
            if ($trafficBackUrl !== null) {
                $settings['trafficBackUrl'] = $trafficBackUrl;
            }
            if ($timezone !== null) {
                $settings['statistics']['timezone'] = $timezone;
            }
            if (!$db->set_common_settings($settings)) {
                throw new RuntimeException('Tracker refused to save common settings');
            }
        }
        foreach ($layouts as $tableType => [$columns, $filters]) {
            ClickController::saveLayout($tableType, null, $columns, $filters);
        }

        return $this->common();
    }

    public function system(Request $request): JsonResponse
    {
        $manager = new SettingsManager($this->context->trackerRoot);
        $manager->recover();
        $catalog = PluginRegistry::catalog();
        $reconciled = $manager->reconcilePlugins(self::pluginSettingsCatalog($catalog));
        return JsonResponse::ok([
            // The admin password is write-only: it is always returned empty.
            'settings' => $manager->adminPayload($reconciled['settings']),
            'revision' => $reconciled['revision'],
            'plugins' => $catalog,
        ]);
    }

    /**
     * Saves system settings. The caller echoes the revision it read; a stale
     * revision is rejected so concurrent edits are never silently overwritten.
     */
    public function updateSystem(Request $request): JsonResponse
    {
        $body = $request->json();
        Input::rejectUnknown($body, ['settings', 'revision']);
        if (!is_array($body['settings'] ?? null) || array_is_list($body['settings'])) {
            throw Input::invalid('settings', 'must be an object');
        }
        Input::rejectUnknown($body['settings'], array_keys(SettingsManager::defaults()));
        $revision = (int)Input::int($body, 'revision', 0, PHP_INT_MAX, null, true);
        // The tracker's own validator does not look at this field.
        if (array_key_exists('logRetentionDays', $body['settings'])) {
            Input::int($body['settings'], 'logRetentionDays', 1, 3650, null, true);
        }

        $manager = new SettingsManager($this->context->trackerRoot);
        try {
            $manager->recover();
            $saved = $manager->save(
                $body['settings'],
                $revision,
                self::pluginSettingsCatalog(PluginRegistry::catalog())
            );
        } catch (SettingsConflictException $exception) {
            throw ApiException::conflict($exception->getMessage(), ['revision' => $manager->revision()], 'revision_conflict');
        } catch (SettingsValidationException $exception) {
            throw ApiException::validation('System settings are invalid.', ['fields' => $exception->errors]);
        }

        return JsonResponse::ok([
            'settings' => $manager->adminPayload($saved['settings']),
            'revision' => $saved['revision'],
        ]);
    }

    /**
     * @param array<string, mixed> $layout
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private static function readDashboardLayout(array $layout): array
    {
        Input::rejectUnknown($layout, ['columns', 'filters']);
        $available = \AvailableColumns::get_columns_for_type('stats');
        $columns = Input::stringList($layout, 'columns', 80, 64);
        if ($columns === []) {
            throw Input::invalid('layouts.dashboard.columns', 'must be a non-empty list');
        }
        $unknown = array_values(array_diff($columns, $available));
        if ($unknown !== []) {
            throw ApiException::validation('Unknown columns: ' . implode(', ', $unknown) . '.', ['allowed' => $available]);
        }
        return [
            $columns,
            Filters::normalize($layout['filters'] ?? null, ClickController::FILTER_FIELDS['allowed'], 'layouts.dashboard.filters'),
        ];
    }

    /**
     * @param array<string, mixed> $catalog
     * @return array{currency: array<string, mixed>, vpn: array<string, mixed>}
     */
    private static function pluginSettingsCatalog(array $catalog): array
    {
        return [
            'currency' => is_array($catalog['currency'] ?? null) ? $catalog['currency'] : [],
            'vpn' => is_array($catalog['vpn'] ?? null) ? $catalog['vpn'] : [],
        ];
    }
}
