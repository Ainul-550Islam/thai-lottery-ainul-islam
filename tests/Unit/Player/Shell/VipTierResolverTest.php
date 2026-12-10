<?php

declare(strict_types=1);

namespace Tests\Unit\Player\Shell;

use App\Services\Player\Shell\VipTierResolver;
use PHPUnit\Framework\TestCase;

final class VipTierResolverTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private function levels(): array
    {
        return [
            ['name' => 'VIP Bronze', 'min_spend' => '0'],
            ['name' => 'VIP Silver', 'min_spend' => '10000.00'],
            ['name' => 'VIP Gold', 'min_spend' => '50000'],
        ];
    }

    public function test_no_levels_means_no_tier_and_never_a_default(): void
    {
        foreach ([null, [], 'x', 5, false] as $levels) {
            $this->assertSame([], VipTierResolver::normalise($levels));
            $this->assertNull(VipTierResolver::resolve($levels, '999999.00'));
        }
    }

    public function test_the_highest_level_the_spend_reaches_wins_and_equal_counts(): void
    {
        $expect = [
            '0' => 'VIP Bronze', '0.00' => 'VIP Bronze', '9999.99' => 'VIP Bronze', '10000' => 'VIP Silver',
            '10000.00' => 'VIP Silver', '49999.99' => 'VIP Silver', '50000.00' => 'VIP Gold', '1000000' => 'VIP Gold',
        ];

        foreach ($expect as $spend => $name) {
            $this->assertSame($name, VipTierResolver::resolve($this->levels(), (string) $spend)['name'] ?? null, "spend $spend");
        }
    }

    public function test_below_the_first_level_there_is_no_tier(): void
    {
        $levels = [['name' => 'VIP Silver', 'min_spend' => '10000']];

        $this->assertNull(VipTierResolver::resolve($levels, '9999.99'));
        $this->assertSame('VIP Silver', VipTierResolver::resolve($levels, '10000')['name']);
    }

    public function test_levels_are_sorted_by_min_spend_whatever_the_config_order(): void
    {
        $shuffled = [$this->levels()[2], $this->levels()[0], $this->levels()[1]];

        $this->assertSame(['VIP Bronze', 'VIP Silver', 'VIP Gold'], array_column(VipTierResolver::normalise($shuffled), 'name'));
        $this->assertSame('VIP Silver', VipTierResolver::resolve($shuffled, '20000')['name']);
    }

    public function test_malformed_levels_are_skipped_and_never_break_the_rest(): void
    {
        $levels = [
            'not an array',
            ['min_spend' => '5'],
            ['name' => '', 'min_spend' => '5'],
            ['name' => '   ', 'min_spend' => '5'],
            ['name' => str_repeat('x', 41), 'min_spend' => '5'],
            ['name' => 'Negative', 'min_spend' => '-5'],
            ['name' => 'Words', 'min_spend' => 'abc'],
            ['name' => 'Exponent', 'min_spend' => '1e3'],
            ['name' => 'Three decimals', 'min_spend' => '10.123'],
            ['name' => 'Null', 'min_spend' => null],
            ['name' => 'Array', 'min_spend' => [1]],
            ['name' => 'Good', 'min_spend' => 100],
        ];

        $this->assertSame([['key' => 'good', 'name' => 'Good', 'minSpend' => '100.00']], VipTierResolver::normalise($levels));
    }

    public function test_the_later_level_wins_when_two_share_a_threshold(): void
    {
        $levels = [['name' => 'First', 'min_spend' => '100'], ['name' => 'Second', 'min_spend' => '100.00']];

        $this->assertSame('Second', VipTierResolver::resolve($levels, '100')['name']);
    }

    public function test_an_unreadable_spend_counts_as_zero(): void
    {
        foreach (['', 'abc', '-1', '1e3', null, [], false] as $spend) {
            $this->assertSame('VIP Bronze', VipTierResolver::resolve($this->levels(), $spend)['name'], var_export($spend, true));
        }
    }

    public function test_comparison_is_exact_decimal_not_float(): void
    {
        $levels = [['name' => 'Top', 'min_spend' => '999999999999.99']];

        $this->assertNull(VipTierResolver::resolve($levels, '999999999999.98'));
        $this->assertSame('Top', VipTierResolver::resolve($levels, '999999999999.99')['name']);
    }

    public function test_a_spend_with_more_than_two_places_is_compared_exactly(): void
    {
        $this->assertSame('VIP Silver', VipTierResolver::resolve($this->levels(), '10000.0000')['name']);
        $this->assertSame('VIP Silver', VipTierResolver::resolve($this->levels(), '10000.0049')['name']);
        $this->assertSame('VIP Bronze', VipTierResolver::resolve($this->levels(), '9999.99999999')['name']);
        $this->assertSame('VIP Silver', VipTierResolver::resolve($this->levels(), 10000)['name'], 'int');
        $this->assertSame('VIP Silver', VipTierResolver::resolve($this->levels(), 10000.5)['name'], 'float');
        $this->assertSame('VIP Bronze', VipTierResolver::resolve($this->levels(), 9999.99)['name'], 'float below');
    }

    public function test_keys_are_taken_from_the_config_or_made_from_the_name(): void
    {
        $out = VipTierResolver::normalise([['name' => 'VIP Gold', 'min_spend' => 1], ['key' => 'plat', 'name' => 'Platinum', 'min_spend' => 2]]);

        $this->assertSame(['vip-gold', 'plat'], array_column($out, 'key'));
    }

    public function test_decimal_accepts_only_plain_non_negative_amounts(): void
    {
        $this->assertSame('12.00', VipTierResolver::decimal('12'));
        $this->assertSame('12.50', VipTierResolver::decimal('0012.5'));
        $this->assertSame('10000.50', VipTierResolver::decimal(10000.5));
        $this->assertSame('7.00', VipTierResolver::decimal(7));
        $this->assertNull(VipTierResolver::decimal('-1'));
        $this->assertNull(VipTierResolver::decimal('1,000'));
        $this->assertNull(VipTierResolver::decimal(''));
        $this->assertNull(VipTierResolver::decimal(null));
    }
}
