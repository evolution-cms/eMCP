<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Support;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

/**
 * Times Evo stores as time() + server_offset_time (pub_date, unpub_date, event_log.createdon).
 *
 * @since 0.3.0
 */
final class LegacyTime
{
    public static function offset(): int
    {
        return (int)evo()->getConfig('server_offset_time');
    }

    /** The current moment as these columns hold it. */
    public static function now(): int
    {
        return time() + self::offset();
    }

    /** ISO 8601 in the site timezone of a stored value, null for "not set". */
    public static function iso(int $stored): ?string
    {
        return $stored > 0 ? self::format($stored - self::offset()) : null;
    }

    /** ISO 8601 in the site timezone of a Unix timestamp. */
    public static function format(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))
            ->format(DATE_ATOM);
    }

    /**
     * Unix timestamp of an ISO 8601 date; without an offset it is in the site timezone.
     *
     * @param  bool  $endOfDay  a date without a time means the end of that day
     */
    public static function parse(string $value, string $field, bool $endOfDay = false): int
    {
        $value = trim($value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?\s?(?:Z|[+-]\d{2}:?\d{2})?)?$/i', $value, $date)
            && checkdate((int)$date[2], (int)$date[3], (int)$date[1])
        ) {
            try {
                $moment = new DateTimeImmutable($value);

                return ($endOfDay && strlen($value) === 10 ? $moment->setTime(23, 59, 59) : $moment)->getTimestamp();
            } catch (\Exception) {
                // 25:61 has the right shape only.
            }
        }

        throw ValidationException::withMessages([$field => "[{$field}] must be an ISO 8601 date, such as 2027-01-31T09:00."]);
    }

    /**
     * Column value of a publication date given as ISO 8601, or as the stored integer that reads return.
     */
    public static function toStored(mixed $value, string $field): int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return self::nonNegative((int)$value, $field);
        }
        if (!is_string($value)) {
            throw ValidationException::withMessages([$field => "[{$field}] must be an ISO 8601 date, or 0 to clear it."]);
        }

        return self::nonNegative(self::parse($value, $field) + self::offset(), $field);
    }

    /**
     * Normalise the publication dates of a field map, and hide or show the document as the manager
     * does when it saves such dates (DocumentSaveService).
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function publication(array $fields): array
    {
        foreach (['pub_date', 'unpub_date'] as $field) {
            if (array_key_exists($field, $fields)) {
                $fields[$field] = self::toStored($fields[$field], $field);
            }
        }

        if (!empty($fields['pub_date'])) {
            if ($fields['pub_date'] > self::now()) {
                $fields['published'] = 0;
            } else {
                // An explicit state wins: a client may send back the old date it has read.
                $fields += ['published' => 1];
            }
        }
        if (!empty($fields['unpub_date']) && $fields['unpub_date'] <= self::now()) {
            $fields['published'] = 0;
        }

        return $fields;
    }

    private static function nonNegative(int $value, string $field): int
    {
        if ($value < 0) {
            throw ValidationException::withMessages([$field => "[{$field}] must not be before 1970."]);
        }

        return $value;
    }
}
