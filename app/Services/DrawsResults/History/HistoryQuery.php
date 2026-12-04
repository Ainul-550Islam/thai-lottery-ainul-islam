<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\History;

use DateTimeImmutable;
use DateTimeZone;

/**
 * A validated, normalised Results History request.
 *
 * ONE PARSER FOR THE JSON ENDPOINT AND THE PAGE
 * The JSON endpoint refuses bad input with 422 and per-field messages; the page
 * (which a person can open with any hand-typed URL) falls back to defaults instead
 * of showing an error. Both call parse() and decide what to do with `errors`.
 *
 * WHAT IT PROTECTS
 *   - the table: the window is bounded (config history.window_days) so no request
 *     can ask for "everything since the beginning", and a span cap bounds one query
 *   - the database: page, per_page and the span are bounded; nothing the caller
 *     sends is ever interpolated into SQL (dates are re-formatted from parsed values)
 *   - the player: a date the calendar cannot contain (2026-02-31) is refused, not
 *     silently rolled to March
 *
 * DATES ARE PAGE-TIMEZONE BUSINESS DATES
 * `from` and `to` are 'Y-m-d' days in the page timezone (Asia/Bangkok), inclusive.
 * `month=YYYY-MM` is shorthand for the first and last day of that month.
 * With no date given, `from` is the start of the window and `to` is open.
 */
final class HistoryQuery
{
    public const LOTTERIES = ['glo', 's88', 'lao', 'pcso'];

    private function __construct(
        public readonly string $lottery,
        public readonly int $page,
        public readonly int $perPage,
        public readonly string $from,
        public readonly ?string $to,
        public readonly ?string $month,
        private readonly string $timezone,
    ) {}

    /**
     * @param  array<string, mixed>  $input  query string / JSON body; unknown keys are ignored
     * @return array{0: self|null, 1: array<string, string>} the query (null when invalid) and field => message
     */
    public static function parse(array $input, HistoryLimits $limits, DateTimeImmutable $now): array
    {
        $errors = [];

        // ?lottery[]=x and friends: a list where a single value belongs is refused,
        // never quietly read as "not given".
        foreach (['lottery', 'page', 'per_page', 'month', 'from', 'to'] as $field) {
            if (isset($input[$field]) && is_array($input[$field])) {
                $errors[$field] = 'Must be a single value.';
            }
        }

        $zone = new DateTimeZone($limits->timezone);
        $today = $now->setTimezone($zone)->setTime(0, 0);
        $windowStart = $today->modify('-'.$limits->windowDays.' days');

        $lottery = self::scalar($input['lottery'] ?? null);
        $lottery = $lottery === null || $lottery === '' ? 'glo' : strtolower($lottery);

        if (! in_array($lottery, self::LOTTERIES, true)) {
            $errors['lottery'] = 'Must be one of: '.implode(', ', self::LOTTERIES).'.';
        }

        $page = self::integer($input['page'] ?? null, 1, 1, $limits->maxPage, 'page', $errors);
        $perPage = self::integer($input['per_page'] ?? null, $limits->defaultPerPage, 1, $limits->maxPerPage, 'per_page', $errors);

        $month = self::scalar($input['month'] ?? null);
        $from = self::scalar($input['from'] ?? null);
        $to = self::scalar($input['to'] ?? null);

        if ($month !== null && $month !== '' && (($from !== null && $from !== '') || ($to !== null && $to !== ''))) {
            $errors['month'] = 'Use either month or from/to, not both.';
        }

        $fromDay = null;
        $toDay = null;
        $monthKey = null;

        if ($month !== null && $month !== '' && ! isset($errors['month'])) {
            if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $m) !== 1) {
                $errors['month'] = 'Must be YYYY-MM.';
            } else {
                $first = new DateTimeImmutable($month.'-01', $zone);
                $fromDay = $first->format('Y-m-d');
                $toDay = $first->modify('last day of this month')->format('Y-m-d');
                $monthKey = $month;
            }
        } else {
            if ($from !== null && $from !== '') {
                $fromDay = self::day($from, 'from', $zone, $errors);
            }

            if ($to !== null && $to !== '') {
                $toDay = self::day($to, 'to', $zone, $errors);
            }
        }

        if ($fromDay !== null && $toDay !== null && $fromDay > $toDay && ! isset($errors['to'])) {
            $errors['to'] = 'Must not be before from.';
        }

        if ($fromDay !== null && $fromDay < $windowStart->format('Y-m-d') && ! isset($errors['from']) && ! isset($errors['month'])) {
            $errors[$monthKey !== null ? 'month' : 'from'] = 'Older than the '.$limits->windowDays.'-day history window.';
        }

        if ($fromDay !== null && $toDay !== null && ! isset($errors['from']) && ! isset($errors['to'])) {
            $span = (int) (new DateTimeImmutable($fromDay, $zone))->diff(new DateTimeImmutable($toDay, $zone))->days;

            if ($span > $limits->maxSpanDays) {
                $errors['to'] = 'The range may span at most '.$limits->maxSpanDays.' days.';
            }
        }

        if ($errors !== []) {
            return [null, $errors];
        }

        return [
            new self($lottery, $page, $perPage, $fromDay ?? $windowStart->format('Y-m-d'), $toDay, $monthKey, $limits->timezone),
            [],
        ];
    }

    /**
     * The window as instants: the start of the `from` day and the end of the `to`
     * day (null when open), expressed in $targetTimezone so they can be bound to the
     * database, which stores times in the application timezone.
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable|null}
     */
    public function range(string $targetTimezone): array
    {
        $page = new DateTimeZone($this->timezone);
        $target = new DateTimeZone($targetTimezone);

        $start = (new DateTimeImmutable($this->from.' 00:00:00', $page))->setTimezone($target);
        $end = $this->to === null
            ? null
            : (new DateTimeImmutable($this->to.' 23:59:59', $page))->setTimezone($target);

        return [$start, $end];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'lottery' => $this->lottery,
            'page' => $this->page,
            'perPage' => $this->perPage,
            'from' => $this->from,
            'to' => $this->to,
            'month' => $this->month,
        ];
    }

    public function withPage(int $page): self
    {
        return new self($this->lottery, max(1, $page), $this->perPage, $this->from, $this->to, $this->month, $this->timezone);
    }

    private static function scalar(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) ? trim($value) : null;
    }

    /**
     * @param  array<string, string>  $errors
     */
    private static function integer(mixed $raw, int $default, int $min, int $max, string $field, array &$errors): int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }

        $value = self::scalar($raw);

        if ($value === null || preg_match('/^\d{1,9}$/', $value) !== 1 || (int) $value < $min || (int) $value > $max) {
            $errors[$field] = 'Must be a whole number from '.$min.' to '.$max.'.';

            return $default;
        }

        return (int) $value;
    }

    /**
     * @param  array<string, string>  $errors
     */
    private static function day(string $value, string $field, DateTimeZone $zone, array &$errors): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $errors[$field] = 'Must be a real date, YYYY-MM-DD.';

            return null;
        }

        return $value;
    }
}
