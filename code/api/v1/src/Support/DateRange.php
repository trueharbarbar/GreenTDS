<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Support;

use DateTimeImmutable;
use DateTimeZone;
use GreenTds\ManagementApi\Http\ApiException;

/**
 * An inclusive reporting period expressed as Unix timestamps.
 */
final class DateRange
{
    private function __construct(
        public readonly int $start,
        public readonly int $end,
        public readonly string $timezone,
    ) {
    }

    /**
     * Reads "from", "to" and "timezone".
     *
     * Each bound accepts a calendar date (YYYY-MM-DD, whole day in the given
     * timezone), an ISO 8601 date-time, or a Unix timestamp. Missing bounds
     * default to today.
     *
     * @param array<string, mixed> $input
     */
    public static function fromInput(array $input, string $defaultTimezone, ?DateTimeImmutable $now = null): self
    {
        $timezone = Input::string($input, 'timezone', 64, false, $defaultTimezone) ?? $defaultTimezone;
        if (!in_array($timezone, timezone_identifiers_list(), true)) {
            throw Input::invalid('timezone', 'must be a valid IANA timezone, e.g. Europe/Moscow');
        }
        $zone = new DateTimeZone($timezone);
        $today = ($now ?? new DateTimeImmutable('now'))->setTimezone($zone)->format('Y-m-d');

        $start = self::parseBound($input['from'] ?? $today, 'from', $zone, false);
        $end = self::parseBound($input['to'] ?? $today, 'to', $zone, true);
        if ($start > $end) {
            throw ApiException::validation("Field 'from' must not be later than 'to'.", ['field' => 'from']);
        }
        return new self($start, $end, $timezone);
    }

    /** Formats a bound the way the tracker's own services expect it (DD.MM.YY). */
    public function legacyDate(bool $end): string
    {
        return (new DateTimeImmutable('@' . ($end ? $this->end : $this->start)))
            ->setTimezone(new DateTimeZone($this->timezone))
            ->format('d.m.y');
    }

    /** @return array{from: int, to: int, timezone: string} */
    public function toArray(): array
    {
        return ['from' => $this->start, 'to' => $this->end, 'timezone' => $this->timezone];
    }

    private static function parseBound(mixed $value, string $field, DateTimeZone $zone, bool $endOfDay): int
    {
        if (is_int($value) || (is_string($value) && preg_match('/^\d{9,11}$/', $value) === 1)) {
            return (int)$value;
        }
        if (!is_string($value) || $value === '') {
            throw Input::invalid($field, 'must be a date (YYYY-MM-DD), an ISO 8601 date-time or a Unix timestamp');
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
            if ($date === false || $date->format('Y-m-d') !== $value) {
                throw Input::invalid($field, 'is not a valid calendar date');
            }
            return ($endOfDay ? $date->setTime(23, 59, 59) : $date)->getTimestamp();
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $value) === 1) {
            try {
                return (new DateTimeImmutable($value, $zone))->getTimestamp();
            } catch (\Exception) {
                throw Input::invalid($field, 'is not a valid date-time');
            }
        }

        throw Input::invalid($field, 'must be a date (YYYY-MM-DD), an ISO 8601 date-time or a Unix timestamp');
    }
}
