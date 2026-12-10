<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

use DateTimeImmutable;

/**
 * Reads a DRAW DATE out of the header search box (its placeholder promises "draw dates").
 *
 * Accepted shapes (case-insensitive, whitespace collapsed, day always before month in numeric dates):
 *   2025-11-16   2025/11/16   2025.11.16        year first
 *   16-11-2025   16/11/2025   16.11.2025        day first (03/04/2025 is 3 April, never March 4)
 *   16 Nov 2025  16 November 2025  16th Nov     day, English month name, optional year
 *   Nov 16 2025  Nov 16, 2025  November 16      English month name, day, optional year
 * A missing year means the year of $now. Years are limited to 2000-2099; impossible dates (31 Feb) are not dates.
 *
 * NOT dates, on purpose: compact digits such as 20251108 (they are the front of ticket numbers like TL20251108001),
 * a bare number, "2025-11" (no day), and anything with other words.
 *
 * The result is the whole calendar day as a half-open window [from, to) in the timezone of $now, so it can be
 * compared with draws.scheduled_at exactly like the rolling ranges in TicketCenterRange are.
 *
 * No framework dependency: this class is unit-testable with plain PHP.
 */
final class TicketCenterSearch
{
    /** @var array<string, int> */
    private const MONTHS = [
        'jan' => 1, 'january' => 1, 'feb' => 2, 'february' => 2, 'mar' => 3, 'march' => 3, 'apr' => 4, 'april' => 4,
        'may' => 5, 'jun' => 6, 'june' => 6, 'jul' => 7, 'july' => 7, 'aug' => 8, 'august' => 8,
        'sep' => 9, 'sept' => 9, 'september' => 9, 'oct' => 10, 'october' => 10, 'nov' => 11, 'november' => 11,
        'dec' => 12, 'december' => 12,
    ];

    /**
     * @return array{from: DateTimeImmutable, to: DateTimeImmutable}|null
     */
    public static function drawDay(?string $term, DateTimeImmutable $now): ?array
    {
        $term = trim((string) preg_replace('/\s+/u', ' ', (string) $term));

        if ($term === '' || mb_strlen($term) > 40) {
            return null;
        }

        $parts = self::parts($term, (int) $now->format('Y'));

        if ($parts === null) {
            return null;
        }

        [$year, $month, $day] = $parts;

        if ($year < 2000 || $year > 2099 || ! checkdate($month, $day, $year)) {
            return null;
        }

        $from = $now->setDate($year, $month, $day)->setTime(0, 0, 0);

        return ['from' => $from, 'to' => $from->modify('+1 day')];
    }

    /**
     * @return array{0: int, 1: int, 2: int}|null [year, month, day]
     */
    private static function parts(string $term, int $defaultYear): ?array
    {
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $term, $m) === 1) {
            return [(int) $m[1], (int) $m[2], (int) $m[3]];
        }

        if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $term, $m) === 1) {
            return [(int) $m[3], (int) $m[2], (int) $m[1]];
        }

        if (preg_match('/^(\d{1,2})(?:st|nd|rd|th)? ([a-z]{3,9})\.?(?:,? (\d{4}))?$/i', $term, $m) === 1) {
            $month = self::MONTHS[strtolower($m[2])] ?? null;

            return $month === null ? null : [isset($m[3]) ? (int) $m[3] : $defaultYear, $month, (int) $m[1]];
        }

        if (preg_match('/^([a-z]{3,9})\.? (\d{1,2})(?:st|nd|rd|th)?(?:,? (\d{4}))?$/i', $term, $m) === 1) {
            $month = self::MONTHS[strtolower($m[1])] ?? null;

            return $month === null ? null : [isset($m[3]) ? (int) $m[3] : $defaultYear, $month, (int) $m[2]];
        }

        return null;
    }
}
