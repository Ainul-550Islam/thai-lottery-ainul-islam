<?php

declare(strict_types=1);

namespace Tests\Unit\Referral;

use App\Services\Affiliate\ReferralChartSeries;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The bucket and series arithmetic behind the referral growth and earnings charts. Pure: a fixed "today" goes in,
 * exact buckets and exact decimal strings come out.
 */
final class ReferralChartSeriesTest extends TestCase
{
    private const TODAY = '2026-11-22 15:30:45';

    private function today(string $when = self::TODAY): DateTimeImmutable
    {
        return new DateTimeImmutable($when);
    }

    /**
     * @param  list<array{0: DateTimeImmutable, 1: DateTimeImmutable}>  $buckets
     * @return list<array{0: string, 1: string}>
     */
    private function spans(array $buckets): array
    {
        return array_map(
            static fn (array $bucket): array => [$bucket[0]->format('Y-m-d H:i:s'), $bucket[1]->format('Y-m-d H:i:s')],
            $buckets,
        );
    }

    public function test_seven_days_make_seven_one_day_buckets_ending_today(): void
    {
        $spans = $this->spans(ReferralChartSeries::dayBuckets($this->today(), 7, 10));

        $this->assertCount(7, $spans);
        $this->assertSame(['2026-11-16 00:00:00', '2026-11-16 23:59:59'], $spans[0]);
        $this->assertSame(['2026-11-22 00:00:00', '2026-11-22 23:59:59'], $spans[6]);
    }

    public function test_thirty_and_ninety_days_are_cut_into_ten_even_buckets(): void
    {
        $thirty = $this->spans(ReferralChartSeries::dayBuckets($this->today(), 30, 10));
        $this->assertCount(10, $thirty);
        $this->assertSame(['2026-10-24 00:00:00', '2026-10-26 23:59:59'], $thirty[0]);
        $this->assertSame(['2026-11-20 00:00:00', '2026-11-22 23:59:59'], $thirty[9]);

        $ninety = $this->spans(ReferralChartSeries::dayBuckets($this->today(), 90, 10));
        $this->assertCount(10, $ninety);
        $this->assertSame('2026-08-25 00:00:00', $ninety[0][0]);
        $this->assertSame(['2026-11-14 00:00:00', '2026-11-22 23:59:59'], $ninety[9]);
    }

    public function test_the_earnings_chart_keeps_one_bucket_per_day_up_to_thirty_then_groups_by_three(): void
    {
        $this->assertCount(30, ReferralChartSeries::dayBuckets($this->today(), 30, 30));
        $this->assertCount(7, ReferralChartSeries::dayBuckets($this->today(), 7, 30));

        $ninety = ReferralChartSeries::dayBuckets($this->today(), 90, 30);
        $this->assertCount(30, $ninety);
        $this->assertSame(
            ['2026-11-20 00:00:00', '2026-11-22 23:59:59'],
            $this->spans($ninety)[29],
        );
    }

    public function test_the_last_bucket_never_runs_past_today_when_the_days_do_not_divide_evenly(): void
    {
        // 7 days in 3 buckets of 3 days would end two days in the future: the last bucket is clamped to today.
        $spans = $this->spans(ReferralChartSeries::dayBuckets($this->today(), 7, 3));

        $this->assertCount(3, $spans);
        $this->assertSame(['2026-11-16 00:00:00', '2026-11-18 23:59:59'], $spans[0]);
        $this->assertSame(['2026-11-22 00:00:00', '2026-11-22 23:59:59'], $spans[2]);
    }

    public function test_degenerate_sizes_still_give_one_valid_bucket(): void
    {
        $spans = $this->spans(ReferralChartSeries::dayBuckets($this->today(), 0, 0));

        $this->assertSame([['2026-11-22 00:00:00', '2026-11-22 23:59:59']], $spans);
    }

    public function test_twelve_months_end_with_the_current_month_cut_at_today(): void
    {
        $spans = $this->spans(ReferralChartSeries::monthBuckets($this->today(), 12));

        $this->assertCount(12, $spans);
        $this->assertSame(['2025-12-01 00:00:00', '2025-12-31 23:59:59'], $spans[0]);
        $this->assertSame(['2026-02-01 00:00:00', '2026-02-28 23:59:59'], $spans[2]);
        $this->assertSame(['2026-11-01 00:00:00', '2026-11-22 23:59:59'], $spans[11]);
    }

    public function test_month_buckets_do_not_overflow_when_today_is_the_thirty_first(): void
    {
        $spans = $this->spans(ReferralChartSeries::monthBuckets($this->today('2026-03-31 08:00:00'), 3));

        $this->assertSame([
            ['2026-01-01 00:00:00', '2026-01-31 23:59:59'],
            ['2026-02-01 00:00:00', '2026-02-28 23:59:59'],
            ['2026-03-01 00:00:00', '2026-03-31 23:59:59'],
        ], $spans);
    }

    public function test_a_cumulative_count_series_grows_inside_the_period_only(): void
    {
        $buckets = ReferralChartSeries::dayBuckets($this->today(), 7, 10);
        $perDay = ['2026-11-16' => 1, '2026-11-19' => '2', '2026-11-22' => 1];

        $series = ReferralChartSeries::series($buckets, $perDay, cumulative: true, labelFormat: 'M d', scale: 0);

        $this->assertSame([1, 1, 1, 3, 3, 3, 4], array_column($series['points'], 'y'));
        $this->assertSame('4', $series['total']);
        $this->assertSame('Nov 16', $series['labels'][0]);
        $this->assertSame('Nov 22', $series['labels'][6]);
        $this->assertSame(array_column($series['points'], 'label'), $series['labels']);
        $this->assertSame(0.0, $series['points'][0]['x']);
        $this->assertSame(0.5, $series['points'][3]['x']);
        $this->assertSame(1.0, $series['points'][6]['x']);
    }

    public function test_an_earnings_series_sums_each_bucket_and_never_drifts_like_a_float(): void
    {
        $buckets = ReferralChartSeries::dayBuckets($this->today(), 7, 10);
        // 0.10 + 0.20 is 0.30000000000000004 as a float; as decimal strings it is exactly 0.30.
        $perDay = ['2026-11-20' => '0.10', '2026-11-21' => '0.20', '2026-11-22' => '10.50'];

        $series = ReferralChartSeries::series($buckets, $perDay, cumulative: false, labelFormat: 'M d', scale: 2);

        $this->assertSame('10.80', $series['total']);
        $this->assertSame([0.0, 0.0, 0.0, 0.0, 0.1, 0.2, 10.5], array_column($series['points'], 'y'));
    }

    public function test_a_bucket_of_several_days_adds_its_days_exactly(): void
    {
        $buckets = ReferralChartSeries::dayBuckets($this->today(), 30, 10);
        // Bucket 9 covers Nov 20-22.
        $perDay = ['2026-11-20' => '1.10', '2026-11-21' => '2.20', '2026-11-22' => '3.30', '2026-10-24' => '0.05'];

        $series = ReferralChartSeries::series($buckets, $perDay, cumulative: false, labelFormat: 'M d', scale: 2);

        $this->assertSame(0.05, $series['points'][0]['y']);
        $this->assertSame(6.6, $series['points'][9]['y']);
        $this->assertSame('6.65', $series['total']);
    }

    public function test_values_a_database_driver_may_return_are_read_safely(): void
    {
        $buckets = ReferralChartSeries::dayBuckets($this->today(), 7, 10);
        $perDay = [
            '2026-11-17' => 1.5,          // float from a driver that does not return exact decimals
            '2026-11-18' => 2,            // int
            '2026-11-19' => 'not-a-number',
            '2026-11-20' => null,
            '2026-11-21' => '1e3',        // scientific notation is not a plain decimal: counted as zero
            '2026-11-22' => '0.005',      // below the cent: truncated by bcmath, never rounded up
        ];

        $series = ReferralChartSeries::series($buckets, $perDay, cumulative: false, labelFormat: 'M d', scale: 2);

        $this->assertSame('3.50', $series['total']);
    }

    public function test_a_single_bucket_series_has_x_zero_and_an_empty_series_is_empty(): void
    {
        $single = ReferralChartSeries::series(
            ReferralChartSeries::dayBuckets($this->today(), 1, 10),
            ['2026-11-22' => 2],
            cumulative: true,
            labelFormat: 'M d',
            scale: 0,
        );
        $this->assertSame(0, $single['points'][0]['x']);
        $this->assertSame(2, $single['points'][0]['y']);

        $empty = ReferralChartSeries::series([], [], cumulative: false, labelFormat: 'M d', scale: 2);
        $this->assertSame(['labels' => [], 'points' => [], 'total' => '0.00', 'best' => null, 'days' => 0], $empty);
    }

    public function test_a_multi_day_bucket_is_labelled_with_its_date_range_when_asked(): void
    {
        $buckets = ReferralChartSeries::dayBuckets($this->today(), 90, 30); // 30 blocks of 3 days, Aug 25 .. Nov 22

        $series = ReferralChartSeries::series($buckets, [], cumulative: false, labelFormat: 'M d', scale: 2, rangeLabels: true);

        $this->assertSame('Aug 25–27', $series['points'][0]['label']);
        $this->assertSame('Aug 31–Sep 02', $series['points'][2]['label']);
        $this->assertSame('Nov 20–22', $series['points'][29]['label']);
        // The axis keeps the short end date, so it stays readable.
        $this->assertSame('Aug 27', $series['labels'][0]);
        $this->assertSame('Nov 22', $series['labels'][29]);
    }

    public function test_range_labels_leave_single_day_buckets_and_the_default_alone(): void
    {
        $buckets = ReferralChartSeries::dayBuckets($this->today(), 7, 10);

        $withRange = ReferralChartSeries::series($buckets, [], cumulative: false, labelFormat: 'M d', scale: 2, rangeLabels: true);
        $without = ReferralChartSeries::series(ReferralChartSeries::dayBuckets($this->today(), 30, 10), [], cumulative: true, labelFormat: 'M d', scale: 0);

        $this->assertSame('Nov 16', $withRange['points'][0]['label']);
        $this->assertSame('Nov 22', $withRange['points'][6]['label']);
        $this->assertSame('Oct 26', $without['points'][0]['label']); // default: the end date, as before
    }

    public function test_the_best_bucket_is_the_largest_sum_the_first_on_a_tie_and_null_when_every_bucket_is_zero(): void
    {
        $buckets = ReferralChartSeries::dayBuckets($this->today(), 7, 10);

        $best = ReferralChartSeries::series($buckets, ['2026-11-18' => '5.00', '2026-11-20' => '5.00', '2026-11-21' => '7.50'], cumulative: false, labelFormat: 'M d', scale: 2);
        $this->assertSame(['amount' => '7.50', 'label' => 'Nov 21'], $best['best']);

        $tie = ReferralChartSeries::series($buckets, ['2026-11-18' => '5.00', '2026-11-20' => '5.00'], cumulative: false, labelFormat: 'M d', scale: 2);
        $this->assertSame(['amount' => '5.00', 'label' => 'Nov 18'], $tie['best']);

        $none = ReferralChartSeries::series($buckets, [], cumulative: false, labelFormat: 'M d', scale: 2);
        $this->assertSame(null, $none['best']);
    }

    public function test_the_best_bucket_of_a_block_series_is_named_by_its_range(): void
    {
        $buckets = ReferralChartSeries::dayBuckets($this->today(), 90, 30);

        $series = ReferralChartSeries::series($buckets, ['2026-11-22' => '65.00', '2026-11-21' => '10.10', '2026-11-19' => '0.35'], cumulative: false, labelFormat: 'M d', scale: 2, rangeLabels: true);

        // Nov 20-22 holds 65.00 + 10.10; Nov 17-19 holds 0.35.
        $this->assertSame(['amount' => '75.10', 'label' => 'Nov 20–22'], $series['best']);
    }

    public function test_the_days_covered_are_counted_exactly(): void
    {
        $count = static fn (array $buckets): int => ReferralChartSeries::series($buckets, [], cumulative: false, labelFormat: 'M d', scale: 2)['days'];

        $this->assertSame(7, $count(ReferralChartSeries::dayBuckets($this->today(), 7, 10)));
        $this->assertSame(30, $count(ReferralChartSeries::dayBuckets($this->today(), 30, 10)));
        $this->assertSame(90, $count(ReferralChartSeries::dayBuckets($this->today(), 90, 30)));
        $this->assertSame(7, $count(ReferralChartSeries::dayBuckets($this->today(), 7, 3))); // the clamped last block
        $this->assertSame(357, $count(ReferralChartSeries::monthBuckets($this->today(), 12))); // Dec 1 2025 .. Nov 22 2026
    }

    public function test_the_month_series_labels_months_with_their_year(): void
    {
        $series = ReferralChartSeries::series(
            ReferralChartSeries::monthBuckets($this->today(), 12),
            ['2026-11-05' => '100.00', '2026-10-31' => '50.25'],
            cumulative: false,
            labelFormat: 'M Y',
            scale: 2,
        );

        $this->assertSame('Dec 2025', $series['labels'][0]);
        $this->assertSame('Nov 2026', $series['labels'][11]);
        $this->assertSame(50.25, $series['points'][10]['y']);
        $this->assertSame(100.0, $series['points'][11]['y']);
        $this->assertSame('150.25', $series['total']);
    }
}
