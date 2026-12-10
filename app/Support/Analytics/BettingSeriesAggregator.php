<?php

declare(strict_types=1);

namespace App\Support\Analytics;

use App\Enums\BetStatus;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Pure aggregation of one member's bets into a continuous day / week / month
 * series plus range totals.
 *
 * No database, no framework, no clock: rows go in, numbers come out, which is
 * what makes the bucketing and the money arithmetic unit-testable.
 *
 * Money rules:
 *  - amounts arrive and leave as plain decimal strings; floats are refused
 *  - every sum and difference is BCMath at scale 2
 *  - the win rate is truncated (not rounded) to two decimals by bcdiv
 *
 * What the numbers mean:
 *  - bets            every bet placed in the bucket, whatever its status
 *  - stake_total     stake of accepted bets (active + won + lost); pending,
 *                    refunded and cancelled bets never put money at risk
 *  - stake_settled   stake of bets that have a result (won + lost)
 *  - winnings_total  payout of won bets
 *  - net_result      winnings_total - stake_settled (an open bet is neither a
 *                    win nor a loss yet, so it is not counted against you)
 *  - win_rate_percent won / (won + lost) * 100, "0.00" when nothing settled
 *
 * Buckets are calendar buckets in the timezone of the range start: days,
 * ISO weeks starting on Monday, or calendar months. Empty buckets are emitted so
 * a chart gets a continuous axis. The first and last bucket are clipped to the
 * requested range, so a "week" at the edge reports only the days inside it.
 */
final class BettingSeriesAggregator
{
    public const INTERVAL_DAY = 'day';

    public const INTERVAL_WEEK = 'week';

    public const INTERVAL_MONTH = 'month';

    private const SCALE = 2;

    /**
     * @return list<string>
     */
    public static function intervals(): array
    {
        return [self::INTERVAL_DAY, self::INTERVAL_WEEK, self::INTERVAL_MONTH];
    }

    /**
     * @param  iterable<array{status: string, stake: string, payout: string, placed_at: DateTimeInterface}>  $rows
     * @return array{totals: array<string, int|string>, series: list<array<string, int|string>>}
     */
    public function aggregate(iterable $rows, DateTimeInterface $from, DateTimeInterface $to, string $interval): array
    {
        if (! in_array($interval, self::intervals(), true)) {
            throw new InvalidArgumentException(sprintf('Unsupported analytics interval "%s".', $interval));
        }

        $start = DateTimeImmutable::createFromInterface($from)->setTime(0, 0, 0);
        $end = DateTimeImmutable::createFromInterface($to)->setTime(23, 59, 59, 999999);

        if ($end < $start) {
            throw new InvalidArgumentException('The analytics range must not end before it starts.');
        }

        $timezone = $start->getTimezone();
        $buckets = $this->emptyBuckets($start, $end, $interval);
        $totals = $this->emptyCounters();

        foreach ($rows as $row) {
            $placedAt = DateTimeImmutable::createFromInterface($row['placed_at'])->setTimezone($timezone);

            if ($placedAt < $start || $placedAt > $end) {
                continue;
            }

            $key = $this->bucketStart($placedAt, $interval)->format('Y-m-d');

            if (! isset($buckets[$key])) {
                continue;
            }

            $this->accumulate($buckets[$key], $row);
            $this->accumulate($totals, $row);
        }

        return [
            'totals' => $this->finalise($totals),
            'series' => array_values(array_map(
                fn (array $bucket): array => $this->finalise($bucket),
                $buckets,
            )),
        ];
    }

    /**
     * @return array<string, array<string, int|string>>
     */
    private function emptyBuckets(DateTimeImmutable $start, DateTimeImmutable $end, string $interval): array
    {
        $buckets = [];
        $cursor = $this->bucketStart($start, $interval);

        while ($cursor <= $end) {
            $next = $this->nextBucketStart($cursor, $interval);
            $naturalEnd = $next->modify('-1 day');

            $periodStart = $cursor < $start ? $start : $cursor;
            $periodEnd = $naturalEnd > $end ? $end : $naturalEnd;

            $buckets[$cursor->format('Y-m-d')] = [
                'period_start' => $periodStart->format('Y-m-d'),
                'period_end' => $periodEnd->format('Y-m-d'),
            ] + $this->emptyCounters();

            $cursor = $next;
        }

        return $buckets;
    }

    private function bucketStart(DateTimeImmutable $moment, string $interval): DateTimeImmutable
    {
        $day = $moment->setTime(0, 0, 0);

        return match ($interval) {
            self::INTERVAL_WEEK => $day->modify(sprintf('-%d days', (int) $day->format('N') - 1)),
            self::INTERVAL_MONTH => $day->modify('first day of this month'),
            default => $day,
        };
    }

    private function nextBucketStart(DateTimeImmutable $bucketStart, string $interval): DateTimeImmutable
    {
        return match ($interval) {
            self::INTERVAL_WEEK => $bucketStart->modify('+7 days'),
            self::INTERVAL_MONTH => $bucketStart->modify('first day of next month'),
            default => $bucketStart->modify('+1 day'),
        };
    }

    /**
     * @return array<string, int|string>
     */
    private function emptyCounters(): array
    {
        return [
            'bets' => 0,
            'won' => 0,
            'lost' => 0,
            'active' => 0,
            'pending' => 0,
            'refunded' => 0,
            'cancelled' => 0,
            'stake_total' => '0.00',
            'stake_settled' => '0.00',
            'winnings_total' => '0.00',
        ];
    }

    /**
     * @param  array<string, int|string>  $counters
     * @param  array{status: string, stake: string, payout: string, placed_at: DateTimeInterface}  $row
     */
    private function accumulate(array &$counters, array $row): void
    {
        $status = BetStatus::tryFrom((string) $row['status']);

        if ($status === null) {
            throw new UnexpectedValueException(sprintf('Unknown bet status "%s".', (string) $row['status']));
        }

        $stake = $this->money($row['stake']);
        $payout = $this->money($row['payout']);

        $counters['bets'] = (int) $counters['bets'] + 1;

        switch ($status) {
            case BetStatus::Won:
                $counters['won'] = (int) $counters['won'] + 1;
                $counters['stake_total'] = bcadd((string) $counters['stake_total'], $stake, self::SCALE);
                $counters['stake_settled'] = bcadd((string) $counters['stake_settled'], $stake, self::SCALE);
                $counters['winnings_total'] = bcadd((string) $counters['winnings_total'], $payout, self::SCALE);
                break;

            case BetStatus::Lost:
                $counters['lost'] = (int) $counters['lost'] + 1;
                $counters['stake_total'] = bcadd((string) $counters['stake_total'], $stake, self::SCALE);
                $counters['stake_settled'] = bcadd((string) $counters['stake_settled'], $stake, self::SCALE);
                break;

            case BetStatus::Active:
                $counters['active'] = (int) $counters['active'] + 1;
                $counters['stake_total'] = bcadd((string) $counters['stake_total'], $stake, self::SCALE);
                break;

            case BetStatus::Pending:
                $counters['pending'] = (int) $counters['pending'] + 1;
                break;

            case BetStatus::Refunded:
                $counters['refunded'] = (int) $counters['refunded'] + 1;
                break;

            case BetStatus::Cancelled:
                $counters['cancelled'] = (int) $counters['cancelled'] + 1;
                break;
        }
    }

    /**
     * @param  array<string, int|string>  $counters
     * @return array<string, int|string>
     */
    private function finalise(array $counters): array
    {
        $won = (int) $counters['won'];
        $settled = $won + (int) $counters['lost'];

        $counters['settled'] = $settled;
        $counters['net_result'] = bcsub((string) $counters['winnings_total'], (string) $counters['stake_settled'], self::SCALE);
        $counters['win_rate_percent'] = $settled === 0
            ? '0.00'
            : bcdiv(bcmul((string) $won, '100', 4), (string) $settled, self::SCALE);

        return $counters;
    }

    private function money(mixed $value): string
    {
        if (! is_string($value) || preg_match('/^-?\d+(\.\d+)?$/', $value) !== 1) {
            throw new UnexpectedValueException('Bet amounts must be plain decimal strings.');
        }

        return $value;
    }
}
