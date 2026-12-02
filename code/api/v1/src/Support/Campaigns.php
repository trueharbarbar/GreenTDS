<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Support;

use Campaign;
use Db;
use ErrorException;
use Throwable;
use GreenTds\ManagementApi\Http\ApiException;

/**
 * Safe access to campaigns: the tracker's own lookups assume the id exists.
 */
final class Campaigns
{
    public function __construct(private readonly Db $db)
    {
    }

    /** @return array<int, string> id => name */
    public function names(): array
    {
        $names = [];
        foreach ($this->db->get_campaigns_list() as $row) {
            $names[(int)$row['id']] = (string)$row['name'];
        }
        return $names;
    }

    /** @return array{id: int, name: string, settings: array<string, mixed>} */
    public function require(int $id): array
    {
        $names = $this->names();
        if (!isset($names[$id])) {
            throw ApiException::notFound("Campaign {$id} does not exist.");
        }
        return ['id' => $id, 'name' => $names[$id], 'settings' => $this->db->get_campaign_settings($id)];
    }

    /**
     * Builds the tracker's Campaign model, turning the warnings and type errors
     * it raises on malformed settings into a catchable failure.
     *
     * @param array<string, mixed> $settings
     */
    public static function model(int $id, array $settings): Campaign
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if (($severity & (E_WARNING | E_USER_WARNING | E_RECOVERABLE_ERROR)) !== 0) {
                throw new ErrorException($message, 0, $severity, $file, $line);
            }
            return true;
        });
        try {
            return new Campaign($id, $settings);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param array<string, mixed> $settings
     * @return ?string null when the tracker can load the settings, otherwise the reason it cannot
     */
    public static function loadError(int $id, array $settings): ?string
    {
        try {
            self::model($id, $settings);
            return null;
        } catch (Throwable $exception) {
            return $exception->getMessage();
        }
    }
}
