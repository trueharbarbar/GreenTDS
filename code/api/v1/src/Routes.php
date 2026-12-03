<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi;

use GreenTds\ManagementApi\Controller\CampaignController;
use GreenTds\ManagementApi\Controller\ClickController;
use GreenTds\ManagementApi\Controller\FileController;
use GreenTds\ManagementApi\Controller\MetaController;
use GreenTds\ManagementApi\Controller\SettingsController;
use GreenTds\ManagementApi\Controller\StatisticsController;
use GreenTds\ManagementApi\Controller\SystemController;
use GreenTds\ManagementApi\Http\Router;
use GreenTds\ManagementApi\Security\Scopes;

/**
 * The complete endpoint table: method, path, required permission, handler.
 */
final class Routes
{
    public static function register(Router $router, Context $context, string $moduleDir): void
    {
        $meta = new MetaController($context, $moduleDir);
        $campaigns = new CampaignController($context);
        $statistics = new StatisticsController($context);
        $clicks = new ClickController($context);
        $settings = new SettingsController($context);
        $files = new FileController($context);
        $system = new SystemController($context);

        // Any valid token.
        $router->add('GET', '/', null, $meta->ping(...));
        $router->add('GET', '/ping', null, $meta->ping(...));
        $router->add('GET', '/auth/token', null, $meta->token(...));
        $router->add('GET', '/auth/scopes', null, $meta->scopes(...));
        $router->add('GET', '/openapi.json', null, $meta->openApi(...));
        $router->add('GET', '/meta/report-fields', null, $meta->reportFields(...));

        // Campaigns.
        $router->add('GET', '/campaigns', Scopes::CAMPAIGNS_READ, $campaigns->index(...));
        $router->add('POST', '/campaigns', Scopes::CAMPAIGNS_WRITE, $campaigns->create(...));
        $router->add('GET', '/campaigns/{id:int}', Scopes::CAMPAIGNS_READ, $campaigns->show(...));
        $router->add('PATCH', '/campaigns/{id:int}', Scopes::CAMPAIGNS_WRITE, $campaigns->update(...));
        $router->add('DELETE', '/campaigns/{id:int}', Scopes::CAMPAIGNS_WRITE, $campaigns->delete(...));
        $router->add('POST', '/campaigns/{id:int}/clone', Scopes::CAMPAIGNS_WRITE, $campaigns->clone(...));
        $router->add('GET', '/campaigns/{id:int}/postback-guide', Scopes::CAMPAIGNS_READ, $campaigns->postbackGuide(...));
        $router->add('GET', '/campaigns/{id:int}/conversion-statuses', Scopes::CAMPAIGNS_READ, $campaigns->statuses(...));
        $router->add('POST', '/campaigns/{id:int}/conversion-statuses', Scopes::CAMPAIGNS_WRITE, $campaigns->createStatus(...));
        $router->add('PATCH', '/campaigns/{id:int}/conversion-statuses/{status}', Scopes::CAMPAIGNS_WRITE, $campaigns->updateStatus(...));
        $router->add('DELETE', '/campaigns/{id:int}/conversion-statuses/{status}', Scopes::CAMPAIGNS_WRITE, $campaigns->deleteStatus(...));
        $router->add('GET', '/campaigns/{id:int}/conversion-statuses/{status}/usage', Scopes::CAMPAIGNS_READ, $campaigns->statusUsage(...));
        $router->add('GET', '/campaigns/{id:int}/report-fields', Scopes::STATS_READ, $meta->campaignReportFields(...));

        // Statistics.
        $router->add('GET', '/statistics/campaigns', Scopes::STATS_READ, $statistics->dashboard(...));
        $router->add('POST', '/campaigns/{id:int}/statistics/query', Scopes::STATS_READ, $statistics->query(...));
        $router->add('GET', '/campaigns/{id:int}/statistics/tables', Scopes::CAMPAIGNS_READ, $statistics->tables(...));
        $router->add('POST', '/campaigns/{id:int}/statistics/tables', Scopes::CAMPAIGNS_WRITE, $statistics->createTable(...));
        $router->add('PUT', '/campaigns/{id:int}/statistics/tables/{name}', Scopes::CAMPAIGNS_WRITE, $statistics->updateTable(...));
        $router->add('DELETE', '/campaigns/{id:int}/statistics/tables/{name}', Scopes::CAMPAIGNS_WRITE, $statistics->deleteTable(...));
        $router->add('GET', '/campaigns/{id:int}/statistics/tables/{name}/data', Scopes::STATS_READ, $statistics->tableData(...));
        $router->add('POST', '/campaigns/{id:int}/statistics/tables/{name}/share', Scopes::CAMPAIGNS_WRITE, $statistics->shareTable(...));

        // Click logs.
        $router->add('GET', '/campaigns/{id:int}/clicks', Scopes::STATS_READ, $clicks->campaignClicks(...));
        $router->add('GET', '/campaigns/{id:int}/click-layouts', Scopes::CAMPAIGNS_READ, $clicks->layouts(...));
        $router->add('PUT', '/campaigns/{id:int}/click-layouts/{view}', Scopes::CAMPAIGNS_WRITE, $clicks->updateLayout(...));
        $router->add('GET', '/trafficback/clicks', Scopes::STATS_READ, $clicks->trafficback(...));
        $router->add('GET', '/clicks/{clickId}', Scopes::STATS_READ, $clicks->show(...));

        // Settings.
        $router->add('GET', '/settings/common', Scopes::SETTINGS_READ, $settings->common(...));
        $router->add('PATCH', '/settings/common', Scopes::SETTINGS_WRITE, $settings->updateCommon(...));
        $router->add('GET', '/settings/system', Scopes::SYSTEM_READ, $settings->system(...));
        $router->add('PUT', '/settings/system', Scopes::SYSTEM_WRITE, $settings->updateSystem(...));

        // Landing and safe page files.
        $router->add('GET', '/files/{type}', Scopes::FILES_READ, $files->folders(...));
        $router->add('POST', '/files/{type}', Scopes::FILES_WRITE, $files->upload(...));
        $router->add('GET', '/files/{type}/{folder}', Scopes::FILES_READ, $files->tree(...));
        $router->add('DELETE', '/files/{type}/{folder}', Scopes::FILES_WRITE, $files->deleteFolder(...));
        $router->add('GET', '/files/{type}/{folder}/file', Scopes::FILES_READ, $files->read(...));
        $router->add('PUT', '/files/{type}/{folder}/file', Scopes::FILES_WRITE, $files->write(...));
        $router->add('DELETE', '/files/{type}/{folder}/file', Scopes::FILES_WRITE, $files->delete(...));
        $router->add('POST', '/files/{type}/{folder}/move', Scopes::FILES_WRITE, $files->move(...));
        $router->add('POST', '/files/{type}/{folder}/directories', Scopes::FILES_WRITE, $files->createDirectory(...));

        // System.
        $router->add('GET', '/system/status', Scopes::SYSTEM_READ, $system->status(...));
        $router->add('GET', '/system/logs', Scopes::SYSTEM_READ, $system->logs(...));
        $router->add('GET', '/system/audit', Scopes::SYSTEM_READ, $system->audit(...));
        $router->add('GET', '/system/domain-check', Scopes::SYSTEM_READ, $system->domainCheck(...));
        $router->add('GET', '/system/backups', Scopes::SYSTEM_READ, $system->backups(...));
        $router->add('POST', '/system/backups', Scopes::SYSTEM_WRITE, $system->createBackup(...));
        $router->add('GET', '/system/backups/operations/{operationId}', Scopes::SYSTEM_READ, $system->backupOperation(...));
        $router->add('DELETE', '/system/backups/{backupId}', Scopes::SYSTEM_WRITE, $system->deleteBackup(...));
        $router->add('POST', '/system/backups/{backupId}/restore', Scopes::SYSTEM_WRITE, $system->restoreBackup(...));
        $router->add('GET', '/system/database', Scopes::SYSTEM_READ, $system->database(...));
        $router->add('POST', '/system/database/cleanup/preview', Scopes::SYSTEM_WRITE, $system->cleanupPreview(...));
        $router->add('POST', '/system/database/cleanup', Scopes::SYSTEM_WRITE, $system->cleanupStart(...));
        $router->add('GET', '/system/database/jobs/current', Scopes::SYSTEM_READ, $system->currentJob(...));
        $router->add('POST', '/system/database/jobs/{jobId}/batch', Scopes::SYSTEM_WRITE, $system->jobBatch(...));
        $router->add('POST', '/system/database/jobs/{jobId}/cancel', Scopes::SYSTEM_WRITE, $system->jobCancel(...));
        $router->add('POST', '/system/database/compact', Scopes::SYSTEM_WRITE, $system->compact(...));
    }
}
