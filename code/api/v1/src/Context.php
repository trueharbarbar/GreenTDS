<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi;

use Db;
use GreenTds\ManagementApi\Security\AuditLog;
use GreenTds\ManagementApi\Security\Principal;
use GreenTds\ManagementApi\Security\Storage;

/**
 * Everything a controller may need for one request.
 */
final class Context
{
    /** @param array<string, mixed> $trackerSettings the tracker's $cloSettings */
    public function __construct(
        public readonly Db $db,
        public readonly array $trackerSettings,
        public readonly string $trackerRoot,
        public readonly string $adminDir,
        public readonly Config $config,
        public readonly Storage $storage,
        public readonly AuditLog $audit,
        public readonly Principal $principal,
    ) {
    }

    /** Timezone used when a request does not name one and no campaign is involved. */
    public function commonTimezone(): string
    {
        $common = $this->db->get_common_settings();
        $timezone = (string)($common['statistics']['timezone'] ?? 'UTC');
        return in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'UTC';
    }
}
