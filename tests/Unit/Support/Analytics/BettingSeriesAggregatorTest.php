<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Analytics;

use App\Support\Analytics\BettingSeriesAggregator;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Pure unit tests: the aggregator touches no database and no framework, so
 * this runs without booting the application.
 */
final class BettingSeriesAggregatorTest extends TestCase
{
    private const ZONE = 'Asia/Bangkok';

    public function test_day_series_is_continuous_and_includes_empty_days(): void
    {
        $result = $this->aggregate([
            $this->bet('lost', '10.00', '0.00', $this->at('2026-11-02')),
            $this->bet('won', '20.00', '50.00', $this->at('2026-11-04')),
        ], '2026-11-01', '2026-11-05', 'day');

        $this->assertCount(5, $result['series']);
        $this->assertSame('2026-11-01', $result['series'][0]['period_start']);
        $this->assertSame('2026-11-01', $result['series'][0]['period_end']);
        $this->assertSame(0, $result['series'][0]['bets']);
        $this->assertSame(1, $result['series'][1]['lost']);
        $this->assertSame('-10.00', $result['series'][1]['net_result']);
        $this->assertSame(1, $result['series'][3]['won']);
        $this->assertSame('30.00', $result['series'][3]['net_result']);
        $this->assertSame('2026-11-05', $result['series'][4]['period_end']);
        $this->assertSame(2, $result['totals']['bets']);
    }

    public function test_single_day_range_produces_exactly_one_bucket(): void
    {
        $result = $this->aggregate([
            $this->bet('won', '5.00', '12.50', $this->at('2026-11-10', '23:59:59')),
        ], '2026-11-10', '2026-11-10', 'day');

        $this->assertCount(1, $result['series']);
        $this->assertSame('12.50', $result['totals']['winnings_total']);
    }

    public function test_money_is_summed_exactly_without_floats(): void
    {
        $result = $this->aggregate([
            $this->bet('lost', '0.10', '0.00', $this->at('2026-11-03')),
            $this->bet('lost', '0.20', '0.00', $this->at('2026-11-03', '13:00:00')),
        ], '2026-11-03', '2026-11-03', 'day');

        // 0.1 + 0.2 is 0.30000000000000004 in binary floating point.
        $this->assertSame('0.30', $result['totals']['stake_total']);

        $large = $this->aggregate([
            $this->bet('lost', '9999999999999999.99', '0.00', $this->at('2026-11-03')),
            $this->bet('lost', '0.01', '0.00', $this->at('2026-11-03', '13:00:00')),
        ], '2026-11-03', '2026-11-03', 'day');

        $this->assertSame('10000000000000000.00', $large['totals']['stake_total']);
    }

    public function test_net_result_and_win_rate_for_settled_bets(): void
    {
        $result = $this->aggregate([
            $this->bet('won', '100.00', '250.00', $this->at('2026-11-02')),
            $this->bet('lost', '50.00', '0.00', $this->at('2026-11-03')),
            $this->bet('lost', '50.00', '0.00', $this->at('2026-11-04')),
        ], '2026-11-01', '2026-11-07', 'day');

        $totals = $result['totals'];

        $this->assertSame(3, $totals['settled']);
        $this->assertSame('200.00', $totals['stake_settled']);
        $this->assertSame('250.00', $totals['winnings_total']);
        $this->assertSame('50.00', $totals['net_result']);
        $this->assertSame('33.33', $totals['win_rate_percent']);
    }

    public function test_a_period_with_only_losses_has_a_negative_net_result(): void
    {
        $result = $this->aggregate([
            $this->bet('lost', '50.00', '0.00', $this->at('2026-11-03')),
        ], '2026-11-03', '2026-11-03', 'day');

        $this->assertSame('-50.00', $result['totals']['net_result']);
        $this->assertSame('0.00', $result['totals']['win_rate_percent']);
    }

    public function test_an_open_bet_is_staked_but_is_neither_a_win_nor_a_loss(): void
    {
        $result = $this->aggregate([
            $this->bet('active', '30.00', '0.00', $this->at('2026-11-03')),
        ], '2026-11-03', '2026-11-03', 'day');

        $totals = $result['totals'];

        $this->assertSame(1, $totals['active']);
        $this->assertSame('30.00', $totals['stake_total']);
        $this->assertSame('0.00', $totals['stake_settled']);
        $this->assertSame('0.00', $totals['net_result']);
        $this->assertSame(0, $totals['settled']);
        $this->assertSame('0.00', $totals['win_rate_percent']);
    }

    public function test_pending_refunded_and_cancelled_bets_are_counted_but_never_staked(): void
    {
        $result = $this->aggregate([
            $this->bet('pending', '10.00', '0.00', $this->at('2026-11-03')),
            $this->bet('refunded', '20.00', '0.00', $this->at('2026-11-03', '13:00:00')),
            $this->bet('cancelled', '40.00', '0.00', $this->at('2026-11-03', '14:00:00')),
        ], '2026-11-03', '2026-11-03', 'day');

        $totals = $result['totals'];

        $this->assertSame(3, $totals['bets']);
        $this->assertSame(1, $totals['pending']);
        $this->assertSame(1, $totals['refunded']);
        $this->assertSame(1, $totals['cancelled']);
        $this->assertSame('0.00', $totals['stake_total']);
    }

    public function test_week_buckets_start_on_monday_and_are_clipped_to_the_range(): void
    {
        // 2026-11-04 is a Wednesday and 2026-11-17 a Tuesday.
        $result = $this->aggregate([], '2026-11-04', '2026-11-17', 'week');

        $periods = array_map(
            static fn (array $bucket): string => $bucket['period_start'].'..'.$bucket['period_end'],
            $result['series'],
        );

        $this->assertSame([
            '2026-11-04..2026-11-08',
            '2026-11-09..2026-11-15',
            '2026-11-16..2026-11-17',
        ], $periods);
    }

    public function test_a_sunday_bet_belongs_to_the_week_that_started_the_previous_monday(): void
    {
        // 2026-11-08 is a Sunday, so its week began on Monday 2026-11-02.
        $result = $this->aggregate([
            $this->bet('lost', '10.00', '0.00', $this->at('2026-11-08', '23:30:00')),
        ], '2026-11-02', '2026-11-15', 'week');

        $this->assertCount(2, $result['series']);
        $this->assertSame('2026-11-02', $result['series'][0]['period_start']);
        $this->assertSame(1, $result['series'][0]['bets']);
        $this->assertSame(0, $result['series'][1]['bets']);
    }

    public function test_month_buckets_follow_calendar_months(): void
    {
        $result = $this->aggregate([
            $this->bet('lost', '10.00', '0.00', $this->at('2026-11-30', '23:59:59')),
            $this->bet('lost', '20.00', '0.00', $this->at('2026-12-01', '00:00:00')),
        ], '2026-10-20', '2026-12-05', 'month');

        $periods = array_map(
            static fn (array $bucket): string => $bucket['period_start'].'..'.$bucket['period_end'],
            $result['series'],
        );

        $this->assertSame([
            '2026-10-20..2026-10-31',
            '2026-11-01..2026-11-30',
            '2026-12-01..2026-12-05',
        ], $periods);
        $this->assertSame('10.00', $result['series'][1]['stake_total']);
        $this->assertSame('20.00', $result['series'][2]['stake_total']);
    }

    public function test_bets_outside_the_range_are_ignored(): void
    {
        $result = $this->aggregate([
            $this->bet('lost', '10.00', '0.00', $this->at('2026-10-31', '23:59:59')),
            $this->bet('lost', '20.00', '0.00', $this->at('2026-11-06', '00:00:00')),
            $this->bet('lost', '30.00', '0.00', $this->at('2026-11-03')),
        ], '2026-11-01', '2026-11-05', 'day');

        $this->assertSame(1, $result['totals']['bets']);
        $this->assertSame('30.00', $result['totals']['stake_total']);
    }

    public function test_a_bet_is_bucketed_in_the_timezone_of_the_range(): void
    {
        // 17:30 UTC on 1 November is 00:30 on 2 November in Bangkok (UTC+7).
        $placedAt = new DateTimeImmutable('2026-11-01 17:30:00', new DateTimeZone('UTC'));

        $result = $this->aggregate([
            $this->bet('lost', '10.00', '0.00', $placedAt),
        ], '2026-11-01', '2026-11-03', 'day');

        $this->assertSame(0, $result['series'][0]['bets']);
        $this->assertSame(1, $result['series'][1]['bets']);
    }

    public function test_an_unsupported_interval_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->aggregate([], '2026-11-01', '2026-11-05', 'year');
    }

    public function test_a_range_that_ends_before_it_starts_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->aggregate([], '2026-11-05', '2026-11-01', 'day');
    }

    public function test_an_unknown_bet_status_is_rejected_instead_of_skipped(): void
    {
        $this->expectException(UnexpectedValueException::class);

        $this->aggregate([
            $this->bet('voided', '10.00', '0.00', $this->at('2026-11-03')),
        ], '2026-11-03', '2026-11-03', 'day');
    }

    public function test_a_float_amount_is_rejected_instead_of_being_summed(): void
    {
        $this->expectException(UnexpectedValueException::class);

        $this->aggregate([
            ['status' => 'lost', 'stake' => 10.5, 'payout' => '0.00', 'placed_at' => $this->at('2026-11-03')],
        ], '2026-11-03', '2026-11-03', 'day');
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{totals: array<string, int|string>, series: list<array<string, int|string>>}
     */
    private function aggregate(array $rows, string $from, string $to, string $interval): array
    {
        return (new BettingSeriesAggregator())->aggregate(
            $rows,
            new DateTimeImmutable($from.' 00:00:00', new DateTimeZone(self::ZONE)),
            new DateTimeImmutable($to.' 00:00:00', new DateTimeZone(self::ZONE)),
            $interval,
        );
    }

    /**
     * @return array{status: string, stake: string, payout: string, placed_at: DateTimeImmutable}
     */
    private function bet(string $status, string $stake, string $payout, DateTimeImmutable $placedAt): array
    {
        return ['status' => $status, 'stake' => $stake, 'payout' => $payout, 'placed_at' => $placedAt];
    }

    private function at(string $date, string $time = '12:00:00'): DateTimeImmutable
    {
        return new DateTimeImmutable($date.' '.$time, new DateTimeZone(self::ZONE));
    }
}
