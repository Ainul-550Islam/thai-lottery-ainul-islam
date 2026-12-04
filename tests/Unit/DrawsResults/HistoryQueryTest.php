<?php

declare(strict_types=1);

namespace Tests\Unit\DrawsResults;

use App\Services\DrawsResults\History\HistoryLimits;
use App\Services\DrawsResults\History\HistoryPage;
use App\Services\DrawsResults\History\HistoryQuery;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * What a Results History request may ask for. Bad input is refused field by field
 * (never rolled over, clamped or guessed), and the window bounds every query.
 */
final class HistoryQueryTest extends TestCase
{
    private function limits(): HistoryLimits
    {
        return new HistoryLimits(defaultPerPage: 20, maxPerPage: 50, windowDays: 730, maxSpanDays: 400, maxPage: 5000, timezone: 'Asia/Bangkok');
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-24T10:00:00+07:00');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: HistoryQuery|null, 1: array<string, string>}
     */
    private function parse(array $input): array
    {
        return HistoryQuery::parse($input, $this->limits(), $this->now());
    }

    public function test_an_empty_request_is_the_newest_glo_results_inside_the_window(): void
    {
        [$q, $errors] = $this->parse([]);

        $this->assertSame([], $errors);
        $this->assertSame(
            ['lottery' => 'glo', 'page' => 1, 'perPage' => 20, 'from' => '2024-11-24', 'to' => null, 'month' => null],
            $q->toArray(),
        );
    }

    public function test_the_lottery_is_case_insensitive_and_must_be_one_of_the_four(): void
    {
        [$q] = $this->parse(['lottery' => 'PCSO']);
        $this->assertSame('pcso', $q->lottery);

        [$none, $errors] = $this->parse(['lottery' => 'bingo']);
        $this->assertNull($none);
        $this->assertArrayHasKey('lottery', $errors);
    }

    public function test_page_and_per_page_are_bounded_whole_numbers(): void
    {
        [$q] = $this->parse(['page' => '3', 'per_page' => 50]);
        $this->assertSame(3, $q->page);
        $this->assertSame(50, $q->perPage);

        foreach (['0', '-1', 'abc', '1.5', '5001', ''] as $bad) {
            if ($bad === '') {
                continue; // an empty value means "not given"
            }
            [$none, $errors] = $this->parse(['page' => $bad]);
            $this->assertNull($none, "page=$bad");
            $this->assertArrayHasKey('page', $errors);
        }

        [, $errors] = $this->parse(['per_page' => '51']);
        $this->assertArrayHasKey('per_page', $errors);
        [, $errors] = $this->parse(['per_page' => '0']);
        $this->assertArrayHasKey('per_page', $errors);
    }

    public function test_a_month_is_the_first_to_the_last_day_of_that_month(): void
    {
        [$q, $errors] = $this->parse(['month' => '2026-02']);
        $this->assertSame([], $errors);
        $this->assertSame('2026-02-01', $q->from);
        $this->assertSame('2026-02-28', $q->to);
        $this->assertSame('2026-02', $q->month);

        [$leap] = $this->parse(['month' => '2026-11']);
        $this->assertSame('2026-11-30', $leap->to);

        foreach (['2026-13', '2026-00', '26-11', '2026-1', 'november'] as $bad) {
            [$none, $errors] = $this->parse(['month' => $bad]);
            $this->assertNull($none, "month=$bad");
            $this->assertArrayHasKey('month', $errors);
        }
    }

    public function test_month_and_from_to_cannot_be_mixed(): void
    {
        [$none, $errors] = $this->parse(['month' => '2026-11', 'from' => '2026-11-01']);
        $this->assertNull($none);
        $this->assertArrayHasKey('month', $errors);
    }

    public function test_dates_must_be_real_and_in_order(): void
    {
        [$q] = $this->parse(['from' => '2026-11-01', 'to' => '2026-11-15']);
        $this->assertSame('2026-11-01', $q->from);
        $this->assertSame('2026-11-15', $q->to);

        foreach (['2026-02-30', '2026/11/01', '01-11-2026', '2026-11-1', 'yesterday'] as $bad) {
            [$none, $errors] = $this->parse(['from' => $bad]);
            $this->assertNull($none, "from=$bad");
            $this->assertArrayHasKey('from', $errors);
        }

        [$none, $errors] = $this->parse(['from' => '2026-11-15', 'to' => '2026-11-01']);
        $this->assertNull($none);
        $this->assertArrayHasKey('to', $errors);
    }

    public function test_a_to_alone_keeps_the_window_start_as_from(): void
    {
        [$q] = $this->parse(['to' => '2026-06-30']);
        $this->assertSame('2024-11-24', $q->from);
        $this->assertSame('2026-06-30', $q->to);
    }

    public function test_nothing_older_than_the_window_can_be_asked_for(): void
    {
        [$ok] = $this->parse(['from' => '2024-11-24']);
        $this->assertNotNull($ok, 'the first day of the window is allowed');

        [$none, $errors] = $this->parse(['from' => '2024-11-23']);
        $this->assertNull($none);
        $this->assertArrayHasKey('from', $errors);

        [$none, $errors] = $this->parse(['month' => '2024-10']);
        $this->assertNull($none);
        $this->assertArrayHasKey('month', $errors);
    }

    public function test_one_request_cannot_span_more_than_the_cap(): void
    {
        [$ok] = $this->parse(['from' => '2025-10-20', 'to' => '2026-11-24']);
        $this->assertNotNull($ok, '400 days is allowed');

        [$none, $errors] = $this->parse(['from' => '2025-10-19', 'to' => '2026-11-24']);
        $this->assertNull($none);
        $this->assertArrayHasKey('to', $errors);
    }

    public function test_a_list_where_one_value_belongs_is_refused(): void
    {
        foreach (['lottery', 'page', 'per_page', 'month', 'from', 'to'] as $field) {
            [$none, $errors] = $this->parse([$field => ['a', 'b']]);
            $this->assertNull($none, $field);
            $this->assertArrayHasKey($field, $errors);
        }
    }

    public function test_unknown_keys_are_ignored(): void
    {
        [$q, $errors] = $this->parse(['lottery' => 'lao', 'sort' => 'asc', 'x' => '1; DROP TABLE draws']);
        $this->assertSame([], $errors);
        $this->assertSame('lao', $q->lottery);
    }

    public function test_the_range_is_whole_page_timezone_days_expressed_in_the_target_timezone(): void
    {
        [$q] = $this->parse(['month' => '2026-11']);
        [$start, $end] = $q->range('UTC');

        // 2026-11-01 00:00 in Bangkok is 2026-10-31 17:00 UTC; the month ends 2026-11-30 23:59:59 Bangkok = 16:59:59 UTC.
        $this->assertSame('2026-10-31T17:00:00+00:00', $start->format(DATE_ATOM));
        $this->assertSame('2026-11-30T16:59:59+00:00', $end->format(DATE_ATOM));

        [$open] = $this->parse([]);
        $this->assertNull($open->range('UTC')[1], 'no to = open ended');
    }

    public function test_with_page_keeps_everything_else(): void
    {
        [$q] = $this->parse(['lottery' => 's88', 'month' => '2026-11', 'per_page' => 10]);
        $next = $q->withPage(4);

        $this->assertSame(4, $next->page);
        $this->assertSame('s88', $next->lottery);
        $this->assertSame('2026-11', $next->month);
        $this->assertSame(10, $next->perPage);
        $this->assertSame(1, $q->withPage(0)->page, 'page never goes below 1');
    }

    public function test_limits_from_config_never_exceed_their_own_maximum(): void
    {
        $limits = HistoryLimits::fromConfig(['per_page' => 500, 'max_per_page' => 30, 'window_days' => 0], 'Asia/Bangkok');

        $this->assertSame(30, $limits->defaultPerPage);
        $this->assertSame(30, $limits->maxPerPage);
        $this->assertSame(1, $limits->windowDays);
    }

    public function test_last_page_counts_partial_pages_and_is_never_zero(): void
    {
        [$q] = $this->parse(['per_page' => 20]);

        $this->assertSame(1, (new HistoryPage($q, [], 0))->lastPage());
        $this->assertSame(1, (new HistoryPage($q, [], 20))->lastPage());
        $this->assertSame(2, (new HistoryPage($q, [], 21))->lastPage());
        $this->assertSame(2, (new HistoryPage($q, [], 40))->lastPage());
        $this->assertSame(3, (new HistoryPage($q, [], 41))->lastPage());

        $array = (new HistoryPage($q, [['drawNo' => 'X']], 41))->toArray();
        $this->assertSame(41, $array['total']);
        $this->assertSame(3, $array['lastPage']);
        $this->assertSame('glo', $array['lottery']);
    }
}
