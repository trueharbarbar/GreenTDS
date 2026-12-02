<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Security;

/**
 * Catalogue of permissions an API token can hold.
 */
final class Scopes
{
    public const ALL = '*';
    public const CAMPAIGNS_READ = 'campaigns:read';
    public const CAMPAIGNS_WRITE = 'campaigns:write';
    public const STATS_READ = 'stats:read';
    public const SETTINGS_READ = 'settings:read';
    public const SETTINGS_WRITE = 'settings:write';
    public const FILES_READ = 'files:read';
    public const FILES_WRITE = 'files:write';
    public const SYSTEM_READ = 'system:read';
    public const SYSTEM_WRITE = 'system:write';

    /** @return array<string, string> scope => description */
    public static function catalogue(): array
    {
        return [
            self::CAMPAIGNS_READ => 'List campaigns and read their full settings (includes campaign API and postback keys).',
            self::CAMPAIGNS_WRITE => 'Create, edit, rename, clone and delete campaigns and their saved statistics tables.',
            self::STATS_READ => 'Read statistics, dashboards and click logs.',
            self::SETTINGS_READ => 'Read common settings: trafficback URL, timezone, table layouts.',
            self::SETTINGS_WRITE => 'Change common settings.',
            self::FILES_READ => 'List and read landing and safe page files.',
            self::FILES_WRITE => 'Upload, edit and delete landing and safe page files. Uploaded PHP is executed by the tracker.',
            self::SYSTEM_READ => 'Read system status, logs, backup list, database summary and the API audit trail.',
            self::SYSTEM_WRITE => 'Change system settings, create/restore/delete backups, delete statistics, compact the database.',
            self::ALL => 'Everything above.',
        ];
    }

    /**
     * @param list<string> $scopes
     * @return list<string> unknown entries
     */
    public static function unknown(array $scopes): array
    {
        return array_values(array_diff($scopes, array_keys(self::catalogue())));
    }

    /**
     * A write scope implies the read scope of the same area.
     *
     * @param list<string> $granted
     */
    public static function allows(array $granted, string $required): bool
    {
        if (in_array(self::ALL, $granted, true) || in_array($required, $granted, true)) {
            return true;
        }
        if (str_ends_with($required, ':read')) {
            return in_array(substr($required, 0, -5) . ':write', $granted, true);
        }
        return false;
    }
}
