<?php

declare(strict_types=1);

namespace Tests\Unit\Player\TicketCenter;

use App\Services\Player\TicketCenter\TicketCenterRange;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class TicketCenterRangeTest extends TestCase
{
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-26 12:00:00');
    }

    public function test_keys_are_the_four_options_of_the_range_select(): void
    {
        $this->assertSame(['7d', '30d', '90d', 'all'], TicketCenterRange::keys());
    }

    public function test_unknown_or_missing_key_falls_back_to_the_default_and_never_to_all(): void
    {
        foreach ([null, '', 'foo', '365d', 'ALL', '30D'] as $input) {
            $range = TicketCenterRange::from($input);
            $this->assertSame('30d', $range->key, 'input: '.var_export($input, true));
            $this->assertFalse($range->isAll());
        }
    }

    public function test_known_keys_resolve(): void
    {
        $this->assertSame(7, TicketCenterRange::from('7d')->days());
        $this->assertSame(30, TicketCenterRange::from('30d')->days());
        $this->assertSame(90, TicketCenterRange::from('90d')->days());
        $this->assertTrue(TicketCenterRange::from('all')->isAll());
        $this->assertNull(TicketCenterRange::from('all')->days());
    }

    public function test_current_window_is_rolling_with_no_upper_bound(): void
    {
        $window = TicketCenterRange::from('7d')->window($this->now());

        $this->assertSame('2026-11-19 12:00:00', $window['from']?->format('Y-m-d H:i:s'));
        $this->assertNull($window['to']);
    }

    public function test_all_has_no_window_and_no_previous_window(): void
    {
        $all = TicketCenterRange::from('all');

        $this->assertSame(['from' => null, 'to' => null], $all->window($this->now()));
        $this->assertNull($all->previousWindow($this->now()));
    }

    public function test_previous_window_is_equally_long_and_ends_exactly_where_the_current_one_starts(): void
    {
        foreach (['7d', '30d', '90d'] as $key) {
            $range = TicketCenterRange::from($key);
            $current = $range->window($this->now());
            $previous = $range->previousWindow($this->now());

            $this->assertNotNull($previous);
            $this->assertEquals($current['from'], $previous['to'], $key.': windows must touch, not overlap');

            $currentLength = $this->now()->getTimestamp() - $current['from']->getTimestamp();
            $previousLength = $previous['to']->getTimestamp() - $previous['from']->getTimestamp();
            $this->assertSame($currentLength, $previousLength, $key.': equal length');
        }
    }
}
