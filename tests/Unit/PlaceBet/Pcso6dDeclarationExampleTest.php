<?php

declare(strict_types=1);

namespace Tests\Unit\PlaceBet;

use PHPUnit\Framework\TestCase;

/**
 * docs/pcso-6d/pcso_6d.declaration.example.php is a document, not code that runs; this test keeps its numbers
 * from drifting away from the rules written next to them (PCSO_6D_SPEC.md): one bet type for every official
 * prize tier of PCSO 6D, and every multiplier = 0.9 x 10^digits.
 */
final class Pcso6dDeclarationExampleTest extends TestCase
{
    /** @var array<string, array{selection_digits: int, match_mode: string, payout_multiplier: string}> */
    private array $betTypes;

    protected function setUp(): void
    {
        $declaration = require __DIR__.'/../../../docs/pcso-6d/pcso_6d.declaration.example.php';

        $this->assertIsArray($declaration);
        $this->assertSame(['pcso_6d'], array_keys($declaration));
        $this->assertSame('PCSO 6D', $declaration['pcso_6d']['name']);

        $this->betTypes = $declaration['pcso_6d']['bet_types'];
    }

    public function test_there_is_one_bet_type_for_every_official_prize_tier_and_no_other(): void
    {
        $expected = ['exact_6d', 'prefix_5d', 'suffix_5d', 'prefix_4d', 'suffix_4d', 'prefix_3d', 'suffix_3d', 'prefix_2d', 'suffix_2d'];

        $this->assertEqualsCanonicalizing($expected, array_keys($this->betTypes));
    }

    public function test_every_bet_type_name_agrees_with_its_width_and_match_mode(): void
    {
        foreach ($this->betTypes as $name => $type) {
            [$mode, $width] = explode('_', $name);

            $this->assertSame((int) rtrim($width, 'd'), $type['selection_digits'], $name.': the width in the name is the selection_digits');
            $this->assertSame($mode, $type['match_mode'], $name.': the first part of the name is the match mode');
        }
    }

    public function test_the_only_exact_bet_has_all_six_digits_and_the_others_are_partial_matches_from_either_end(): void
    {
        $exact = array_filter($this->betTypes, static fn (array $type): bool => $type['match_mode'] === 'exact');

        $this->assertSame(['exact_6d'], array_keys($exact));

        foreach ($this->betTypes as $name => $type) {
            if ($type['match_mode'] !== 'exact') {
                $this->assertContains($type['match_mode'], ['prefix', 'suffix'], $name);
                $this->assertGreaterThanOrEqual(2, $type['selection_digits'], $name);
                $this->assertLessThanOrEqual(5, $type['selection_digits'], $name);
            }
        }
    }

    public function test_every_prefix_width_has_its_suffix_twin_with_the_same_multiplier(): void
    {
        foreach ([5, 4, 3, 2] as $width) {
            $this->assertSame($this->betTypes['prefix_'.$width.'d']['payout_multiplier'], $this->betTypes['suffix_'.$width.'d']['payout_multiplier'], $width.' digits: the two ends are the same bet in odds');
        }
    }

    public function test_every_multiplier_is_the_fair_odds_less_a_ten_percent_edge(): void
    {
        foreach ($this->betTypes as $name => $type) {
            $fair = 10 ** $type['selection_digits']; // 1 in 10^digits
            $expected = (string) (int) round($fair * 0.9);

            $this->assertSame($expected, $type['payout_multiplier'], $name);
            $this->assertIsString($type['payout_multiplier'], $name.': multipliers are strings in the lane config, as in the lane tests');
        }
    }
}
