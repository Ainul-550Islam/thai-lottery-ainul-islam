<?php

declare(strict_types=1);

namespace Tests\Unit\Player\TicketCenter;

use App\Services\Player\TicketCenter\TicketCenterSearch;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class TicketCenterSearchTest extends TestCase
{
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-04 10:00:00', new DateTimeZone('Asia/Bangkok'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    private static function dates(): array
    {
        return [
            'iso' => ['2025-11-16', '2025-11-16'],
            'iso slashes' => ['2025/11/16', '2025-11-16'],
            'iso dots' => ['2025.11.16', '2025-11-16'],
            'iso single digits' => ['2025-1-6', '2025-01-06'],
            'day first dashes' => ['16-11-2025', '2025-11-16'],
            'day first slashes' => ['16/11/2025', '2025-11-16'],
            'day first dots' => ['16.11.2025', '2025-11-16'],
            'day first single digits' => ['6/1/2025', '2025-01-06'],
            'day first is never month first' => ['03/04/2025', '2025-04-03'],
            'day month-abbr year' => ['16 Nov 2025', '2025-11-16'],
            'day full month year' => ['16 November 2025', '2025-11-16'],
            'ordinal' => ['16th Nov 2025', '2025-11-16'],
            'ordinal first, lower case' => ['1st dec 2025', '2025-12-01'],
            'month first' => ['Nov 16 2025', '2025-11-16'],
            'month first with comma' => ['Nov 16, 2025', '2025-11-16'],
            'full month first, no year' => ['november 16', '2026-11-16'],
            'upper case, no year' => ['16 NOV', '2026-11-16'],
            'abbreviation with dot' => ['16 Nov.', '2026-11-16'],
            'sept' => ['Sept 3 2025', '2025-09-03'],
            'leap day' => ['29 Feb 2024', '2024-02-29'],
            'leap day, numeric' => ['29/02/2024', '2024-02-29'],
            'whitespace is collapsed' => ['  16   Nov   2025  ', '2025-11-16'],
        ];
    }

    public function test_a_date_becomes_that_calendar_day(): void
    {
        foreach (self::dates() as $label => [$term, $expected]) {
            $day = TicketCenterSearch::drawDay($term, $this->now());

            $this->assertNotNull($day, "$label: $term");
            $this->assertSame($expected.' 00:00:00', $day['from']->format('Y-m-d H:i:s'), "$label: $term");
        }
    }

    /** @return array<string, array{0: ?string}> */
    private static function notDates(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'spaces' => ['   '],
            'bare number' => ['16'],
            'six digits (a ticket number)' => ['123456'],
            'ticket id' => ['TL20251108001'],
            'compact digits are the front of a ticket number' => ['20251108'],
            'no day' => ['2025-11'],
            'month and year' => ['Nov 2025'],
            'only a month' => ['Nov'],
            'unknown month' => ['16 Foo 2025'],
            'month-first numeric is not read' => ['11/16/2025'],
            'year too old' => ['16 Nov 1999'],
            'year too far' => ['16 Nov 2100'],
            '31 February' => ['31 Feb 2025'],
            '29 February in a common year' => ['29 Feb 2025'],
            '31 April' => ['31 Apr 2025'],
            'month 13' => ['2025-13-01'],
            'month 0' => ['2025-00-10'],
            'day 0' => ['00/01/2025'],
            'extra words' => ['draw 16 Nov 2025'],
            'with a time' => ['16 Nov 2025 22:00'],
            'too long' => [str_repeat('1', 41)],
        ];
    }

    public function test_anything_else_is_not_a_date(): void
    {
        foreach (self::notDates() as $label => [$term]) {
            $this->assertNull(TicketCenterSearch::drawDay($term, $this->now()), "$label: ".var_export($term, true));
        }
    }

    public function test_the_window_is_the_whole_day_in_the_timezone_of_now(): void
    {
        $day = TicketCenterSearch::drawDay('16 Nov 2025', $this->now());

        $this->assertNotNull($day);
        $this->assertSame('Asia/Bangkok', $day['from']->getTimezone()->getName());
        $this->assertSame('2025-11-16 00:00:00', $day['from']->format('Y-m-d H:i:s'));
        $this->assertSame('2025-11-17 00:00:00', $day['to']->format('Y-m-d H:i:s'));
        $this->assertSame(86400, $day['to']->getTimestamp() - $day['from']->getTimestamp());
    }

    public function test_the_last_day_of_a_month_and_of_a_year_roll_over_correctly(): void
    {
        $this->assertSame('2026-01-01', TicketCenterSearch::drawDay('31 Dec 2025', $this->now())['to']->format('Y-m-d'));
        $this->assertSame('2025-03-01', TicketCenterSearch::drawDay('28 Feb 2025', $this->now())['to']->format('Y-m-d'));
        $this->assertSame('2024-03-01', TicketCenterSearch::drawDay('29 Feb 2024', $this->now())['to']->format('Y-m-d'));
    }

    public function test_a_missing_year_is_the_year_of_now(): void
    {
        $in2027 = new DateTimeImmutable('2027-02-01 09:00:00', new DateTimeZone('Asia/Bangkok'));

        $this->assertSame('2027-11-16', TicketCenterSearch::drawDay('16 Nov', $in2027)['from']->format('Y-m-d'));
    }
}
