<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

/**
 * The pure part of reading a lottery: turning what a lane stored into the rows the
 * Draws & Results pages show.
 *
 * WHY THIS IS NOT INSIDE THE READERS
 * A reader is a thin adapter: it asks its lane for rows (the only part that needs a
 * database) and hands them here. Every decision that changes what a player SEES -
 * what counts as a valid digit string, which 2D face a GLO row gets, what a draw's
 * time is in the page timezone, which import wins when a draw has two, whether a
 * source is a demo - lives in this class, takes plain values and returns plain
 * values, so it is covered by tests that run in milliseconds without Laravel.
 *
 * Digits are STRINGS end to end. A first prize of 012345 reaches the browser as
 * "012345"; there is no integer cast anywhere in this class.
 */
final class RowFactory
{
    /**
     * A digit string as a list of single-digit strings, or null when it is not a
     * non-empty run of ASCII digits (so "12a4", "", " " and null never become balls).
     *
     * @return list<string>|null
     */
    public static function balls(mixed $digits): ?array
    {
        if (! is_string($digits)) {
            return null;
        }

        $digits = trim($digits);

        if ($digits === '' || ! ctype_digit($digits)) {
            return null;
        }

        return str_split($digits);
    }

    /**
     * A two-digit number (the GLO "2D"), or null. Exactly two digits: "7" is not
     * padded to "07" and "123" is not cut to "12" - that would be inventing digits.
     */
    public static function twoDigit(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return preg_match('/^\d{2}$/', $value) === 1 ? $value : null;
    }

    /**
     * A declared money amount as a decimal STRING, or null.
     *
     * Null is returned for anything that is not a plain positive decimal, including
     * the "0.00" a catalogue uses for an undeclared tier: that means "unknown", and
     * the page renders unknown as a dash, never as a prize of nothing. There is no
     * arithmetic here, so no float ever touches a figure.
     */
    public static function amount(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        if (preg_match('/^\d+(\.\d+)?$/', $value) !== 1 || preg_match('/[1-9]/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    /**
     * The face a GLO row shows in "Latest Results": the 2D as two balls when the
     * draw recorded one, otherwise the six-digit first prize as six balls.
     *
     * @return array{label: string, balls: list<string>}
     */
    public static function gloFace(?string $twoDigit, string $firstPrize): array
    {
        if ($twoDigit !== null && self::twoDigit($twoDigit) !== null) {
            return ['label' => 'GLO L6 – 2D', 'balls' => str_split($twoDigit)];
        }

        return ['label' => 'GLO L6', 'balls' => str_split($firstPrize)];
    }

    /**
     * An instant, shown in the page timezone.
     *
     * @return array{at: string|null, date: string|null} ISO-8601 instant and its 'Y-m-d' in $timezone
     */
    public static function moment(DateTimeInterface|string|null $value, string $timezone): array
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return ['at' => null, 'date' => null];
        }

        try {
            $moment = $value instanceof DateTimeInterface
                ? DateTimeImmutable::createFromInterface($value)
                : new DateTimeImmutable(trim($value));
            $local = $moment->setTimezone(new DateTimeZone($timezone));
        } catch (Throwable) {
            return ['at' => null, 'date' => null];
        }

        return ['at' => $local->format(DATE_ATOM), 'date' => $local->format('Y-m-d')];
    }

    /**
     * A business date plus a wall-clock time in the lane's own timezone, shown in the
     * page timezone (a PCSO draw is "2026-11-24 at 21:00 in the draw's zone").
     *
     * A date without a usable time gives the date only: the page then shows the date
     * and no time, never a made-up 00:00.
     *
     * @return array{at: string|null, date: string|null}
     */
    public static function localMoment(?string $date, ?string $time, string $zone, string $timezone): array
    {
        if ($date === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $d) !== 1 || ! checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
            return ['at' => null, 'date' => null];
        }

        if ($time === null || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            return ['at' => null, 'date' => $date];
        }

        try {
            $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$time, new DateTimeZone($zone));
        } catch (Throwable) {
            $local = false;
        }

        if (! $local instanceof DateTimeImmutable) {
            return ['at' => null, 'date' => $date];
        }

        $shown = $local->setTimezone(new DateTimeZone($timezone));

        return ['at' => $shown->format(DATE_ATOM), 'date' => $shown->format('Y-m-d')];
    }

    /**
     * Is this digit-game import from a demo source? Fixture providers exist only
     * outside production and their rows are flagged so the page can say so.
     */
    public static function isSampleSource(mixed $source): bool
    {
        return is_string($source) && str_contains(strtolower($source), 'fixture');
    }

    /**
     * Published digit-game imports, one per draw, newest import winning.
     *
     * Input is GameResultIngestionService::recent() output (newest import first). A
     * row counts only when it is `published` AND carries a pure digit string AND names
     * a draw. A staged, rejected, superseded or pruned import is not a result, and a
     * published one without digits cannot be shown as one.
     *
     * @param  list<array<string, mixed>>  $imports
     * @return array<string, array<string, mixed>> keyed by draw number
     */
    public static function publishedByDraw(array $imports, string $publishedStatus = 'published'): array
    {
        $byDraw = [];

        foreach ($imports as $row) {
            if (($row['status'] ?? null) !== $publishedStatus || self::balls($row['digits'] ?? null) === null) {
                continue;
            }

            $drawNo = trim((string) ($row['draw_no'] ?? ''));

            if ($drawNo === '') {
                continue;
            }

            $byDraw[$drawNo] ??= $row;
        }

        return $byDraw;
    }

    /**
     * Newest DRAW first (import order is not draw order); a draw with no known time
     * sorts last; ties go to the newer import.
     *
     * @param  list<array{ts: int, importId: int}>  $items
     * @return list<array{ts: int, importId: int}>
     */
    public static function sortNewestFirst(array $items): array
    {
        usort($items, static fn (array $a, array $b): int => [$b['ts'], $b['importId']] <=> [$a['ts'], $a['importId']]);

        return $items;
    }

    /**
     * @param  list<string>  $balls
     * @return array<string, mixed>
     */
    public static function latestRow(string $label, string $drawNo, array $moment, array $balls, ?string $url, bool $sample): array
    {
        return [
            'label' => $label,
            'drawNo' => $drawNo,
            'at' => $moment['at'],
            'date' => $moment['date'],
            'balls' => $balls,
            'url' => $url,
            'sample' => $sample,
        ];
    }

    /**
     * @param  list<string>  $balls
     * @param  list<array{label: string, balls: list<string>}>  $extras  secondary numbers (e.g. GLO 2D), history page only
     * @return array<string, mixed>
     */
    public static function historyRow(string $drawNo, array $moment, array $balls, ?string $jackpot, ?string $url, bool $sample, array $extras = [], string $status = 'published'): array
    {
        return [
            'drawNo' => $drawNo,
            'at' => $moment['at'],
            'date' => $moment['date'],
            'balls' => $balls,
            'extras' => $extras,
            'jackpot' => $jackpot,
            'url' => $url,
            'sample' => $sample,
            'status' => $status,
        ];
    }
}
