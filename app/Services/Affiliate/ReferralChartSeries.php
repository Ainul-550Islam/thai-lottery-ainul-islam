<?php

declare(strict_types=1);

namespace App\Services\Affiliate;

use DateTimeImmutable;

/**
 * Pure chart arithmetic for the Referral & Affiliate Center pages: split a period into evenly sized day or month
 * ranges and fold per-day values into a drawable series.
 *
 * NO DATABASE, NO FRAMEWORK, NO CLOCK. The caller hands in "today" and the per-day values, so every result is
 * exactly reproducible in a unit test.
 *
 * MONEY NEVER BECOMES A FLOAT HERE. Per-day values are decimal strings and every sum is bcmath. The one number
 * that must leave this class as a JSON number is a point's `y` (the chart script rejects strings); it is produced
 * by parsing the exact decimal string as JSON, never by a float cast or float arithmetic.
 */
final class ReferralChartSeries
{
    /**
     * Evenly sized day buckets ending today: 7 days -> 7 buckets; 30 or 90 days -> at most $maxPoints buckets.
     *
     * @return list<array{0: DateTimeImmutable, 1: DateTimeImmutable}> [from 00:00:00, to 23:59:59] per bucket
     */
    public static function dayBuckets(DateTimeImmutable $today, int $days, int $maxPoints): array
    {
        $days = max(1, $days);
        $maxPoints = max(1, $maxPoints);

        $today = $today->setTime(0, 0, 0);
        $lastMoment = $today->setTime(23, 59, 59);
        $start = $today->modify('-'.($days - 1).' days');
        $size = (int) ceil($days / min($days, $maxPoints));
        $count = (int) ceil($days / $size);

        $buckets = [];
        for ($i = 0; $i < $count; $i++) {
            $from = $start->modify('+'.($i * $size).' days');
            $to = $from->modify('+'.($size - 1).' days')->setTime(23, 59, 59);
            $buckets[] = [$from, $to > $lastMoment ? $lastMoment : $to];
        }

        return $buckets;
    }

    /**
     * One bucket per calendar month, the current month last. The current month ends today, not at month end.
     *
     * @return list<array{0: DateTimeImmutable, 1: DateTimeImmutable}>
     */
    public static function monthBuckets(DateTimeImmutable $today, int $months): array
    {
        $months = max(1, $months);

        $lastMoment = $today->setTime(23, 59, 59);
        // Day 1 first, then step by whole months: stepping from the 31st would overflow into the next month.
        $first = $today->modify('first day of this month')->setTime(0, 0, 0)->modify('-'.($months - 1).' months');

        $buckets = [];
        for ($i = 0; $i < $months; $i++) {
            $from = $first->modify('+'.$i.' months');
            $to = $from->modify('last day of this month')->setTime(23, 59, 59);
            $buckets[] = [$from, $to > $lastMoment ? $lastMoment : $to];
        }

        return $buckets;
    }

    /**
     * Fold per-day values into one point per bucket.
     *
     * $scale 0 is a count series (integers), $scale 2 is money (decimal strings). A cumulative series restarts at
     * zero at the first bucket: it shows growth INSIDE the chosen period, not an all-time running total.
     *
     * `labels` are the short axis labels (each bucket's end date). With $rangeLabels a multi-day bucket's own point
     * label is its date range ("Oct 27–29"), so a three-day total is never mistaken for one day's.
     *
     * @param  list<array{0: DateTimeImmutable, 1: DateTimeImmutable}>  $buckets
     * @param  array<string, int|float|string|null>  $perDay  Y-m-d => count (scale 0) or decimal amount (scale 2)
     * @return array{
     *     labels: list<string>,
     *     points: list<array{x: int|float, y: int|float, label: string}>,
     *     total: string,
     *     best: array{amount: string, label: string}|null,
     *     days: int
     * } `total` is the sum of every per-day value inside the buckets, as an exact decimal string; `best` is the
     *   bucket with the largest sum (null when every bucket is zero); `days` is the calendar days the buckets cover
     */
    public static function series(
        array $buckets,
        array $perDay,
        bool $cumulative,
        string $labelFormat,
        int $scale,
        bool $rangeLabels = false,
    ): array {
        $scale = max(0, $scale);
        $running = self::decimal(0, $scale);
        $labels = [];
        $points = [];
        $lastIndex = count($buckets) - 1;
        $best = null;
        $days = 0;

        foreach (array_values($buckets) as $index => [$from, $to]) {
            $bucketSum = self::decimal(0, $scale);
            for ($day = $from->setTime(0, 0, 0); $day <= $to; $day = $day->modify('+1 day')) {
                $bucketSum = bcadd($bucketSum, self::decimal($perDay[$day->format('Y-m-d')] ?? 0, $scale), $scale);
            }

            $running = bcadd($running, $bucketSum, $scale);
            $label = $to->format($labelFormat);
            $pointLabel = $rangeLabels ? self::rangeLabel($from, $to) : $label;
            $labels[] = $label;
            $points[] = [
                'x' => $lastIndex > 0 ? round($index / $lastIndex, 6) : 0,
                'y' => self::chartNumber($cumulative ? $running : $bucketSum),
                'label' => $pointLabel,
            ];
            $days += (int) $from->setTime(0, 0, 0)->diff($to->setTime(0, 0, 0))->days + 1;
            if (bccomp($bucketSum, self::decimal(0, $scale), $scale) > 0
                && ($best === null || bccomp($bucketSum, $best['amount'], $scale) > 0)) {
                $best = ['amount' => $bucketSum, 'label' => $pointLabel];
            }
        }

        return ['labels' => $labels, 'points' => $points, 'total' => $running, 'best' => $best, 'days' => $days];
    }

    /**
     * "Oct 27" for a single day, "Oct 27–29" inside one month, "Oct 30–Nov 01" across a month boundary.
     */
    private static function rangeLabel(DateTimeImmutable $from, DateTimeImmutable $to): string
    {
        if ($from->format('Y-m-d') === $to->format('Y-m-d')) {
            return $to->format('M d');
        }

        return $from->format('Y-m') === $to->format('Y-m')
            ? $from->format('M d').'–'.$to->format('d')
            : $from->format('M d').'–'.$to->format('M d');
    }

    /**
     * A database value (string, int or driver float) as a bcmath-safe decimal string with exactly $scale decimals.
     * Anything that is not a plain decimal is read as zero rather than poisoning a whole chart.
     */
    public static function decimal(int|float|string|null $value, int $scale): string
    {
        $text = is_string($value) ? trim($value) : (string) ($value ?? 0);

        return preg_match('/^-?\d+(\.\d+)?$/', $text) === 1
            ? bcadd($text, '0', $scale)
            : bcadd('0', '0', $scale);
    }

    /**
     * The JSON number for an exact decimal string. Parsing it as JSON keeps the value exact to the decimals it was
     * rounded to and needs no float cast; a count stays an integer.
     */
    private static function chartNumber(string $decimal): int|float
    {
        $number = json_decode($decimal);

        return is_int($number) || is_float($number) ? $number : 0;
    }
}
