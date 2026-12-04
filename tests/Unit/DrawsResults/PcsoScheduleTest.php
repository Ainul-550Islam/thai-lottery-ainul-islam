<?php

declare(strict_types=1);

namespace Tests\Unit\DrawsResults;

use App\Services\DrawsResults\Support\PcsoSchedule;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The operator-declared PCSO schedule: nothing is assumed, so an empty or broken
 * declaration means "no countdown", and a declared one is computed in the draw's own
 * timezone.
 */
final class PcsoScheduleTest extends TestCase
{
    /**
     * @param  list<int|string>  $days
     * @param  list<string>  $times
     */
    private function schedule(array $days, array $times, string $zone = 'Asia/Manila'): PcsoSchedule
    {
        return PcsoSchedule::fromConfig(['timezone' => $zone, 'days' => $days, 'times' => $times]);
    }

    public function test_nothing_declared_means_no_next_draw(): void
    {
        $this->assertFalse($this->schedule([], [])->isDeclared());
        $this->assertNull($this->schedule([], [])->next(new DateTimeImmutable('2026-11-24T10:00:00+07:00')));
        $this->assertNull($this->schedule([2, 4, 6], [])->next(new DateTimeImmutable('2026-11-24T10:00:00+07:00')), 'days without times is not a schedule');
        $this->assertNull($this->schedule([], ['21:00'])->next(new DateTimeImmutable('2026-11-24T10:00:00+07:00')), 'times without days is not a schedule');
        $this->assertNull(PcsoSchedule::fromConfig([])->next(new DateTimeImmutable('2026-11-24T10:00:00+07:00')));
    }

    public function test_the_next_draw_today_when_its_time_has_not_come(): void
    {
        // 2026-11-24 is a Tuesday. 10:00 Bangkok = 11:00 Manila: the 21:00 Manila draw is still ahead.
        $next = $this->schedule([2, 4, 6], ['21:00'])->next(new DateTimeImmutable('2026-11-24T10:00:00+07:00'));

        $this->assertSame('2026-11-24 21:00 Asia/Manila', $next->format('Y-m-d H:i').' '.$next->getTimezone()->getName());
    }

    public function test_after_todays_draw_it_is_the_next_declared_day(): void
    {
        // Tuesday 22:30 Manila: Tuesday's draw is over; the next declared day is Thursday.
        $next = $this->schedule([2, 4, 6], ['21:00'])->next(new DateTimeImmutable('2026-11-24T22:30:00+08:00'));

        $this->assertSame('2026-11-26 21:00', $next->format('Y-m-d H:i'));
    }

    public function test_a_draw_exactly_now_is_not_next(): void
    {
        $next = $this->schedule([2, 4, 6], ['21:00'])->next(new DateTimeImmutable('2026-11-24T21:00:00+08:00'));

        $this->assertSame('2026-11-26 21:00', $next->format('Y-m-d H:i'));
    }

    public function test_the_first_declared_time_after_now_wins_when_there_are_several(): void
    {
        $schedule = $this->schedule([2], ['21:00', '14:00', '17:00']);

        $this->assertSame('2026-11-24 17:00', $schedule->next(new DateTimeImmutable('2026-11-24T15:00:00+08:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-11-24 21:00', $schedule->next(new DateTimeImmutable('2026-11-24T17:00:01+08:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-12-01 14:00', $schedule->next(new DateTimeImmutable('2026-11-24T21:00:01+08:00'))->format('Y-m-d H:i'));
    }

    public function test_the_weekday_is_read_in_the_draws_timezone_not_utc(): void
    {
        // 18:00 UTC on Tuesday is 02:00 WEDNESDAY in Manila. Tuesday's draw is long over,
        // Wednesday is not declared, so the next one is Thursday - not "tomorrow in UTC".
        $next = $this->schedule([2, 4], ['21:00'])->next(new DateTimeImmutable('2026-11-24T18:00:00+00:00'));

        $this->assertSame('2026-11-26 21:00', $next->format('Y-m-d H:i'));
    }

    public function test_sunday_is_day_seven(): void
    {
        $next = $this->schedule([7], ['09:30'])->next(new DateTimeImmutable('2026-11-24T10:00:00+07:00'));

        $this->assertSame('2026-11-29 09:30', $next->format('Y-m-d H:i'));
    }

    public function test_malformed_entries_are_dropped_not_guessed(): void
    {
        $schedule = $this->schedule(['x', 9, 0, '3', -1], ['25:00', '9:00', '21:00', 'noon']);

        $this->assertTrue($schedule->isDeclared());
        $next = $schedule->next(new DateTimeImmutable('2026-11-24T10:00:00+07:00'));
        $this->assertSame('2026-11-25 21:00', $next->format('Y-m-d H:i'), 'only Wednesday (3) at 21:00 survives');
    }

    public function test_an_unknown_timezone_means_not_declared(): void
    {
        $this->assertFalse($this->schedule([2], ['21:00'], 'Nowhere/Land')->isDeclared());
        $this->assertNull($this->schedule([2], ['21:00'], '')->next(new DateTimeImmutable('2026-11-24T10:00:00+07:00')));
    }

    public function test_the_result_can_be_converted_to_any_timezone(): void
    {
        $next = $this->schedule([2], ['21:00'])->next(new DateTimeImmutable('2026-11-24T10:00:00+07:00'));

        $this->assertSame('2026-11-24T20:00:00+07:00', $next->setTimezone(new \DateTimeZone('Asia/Bangkok'))->format(DATE_ATOM));
    }
}
