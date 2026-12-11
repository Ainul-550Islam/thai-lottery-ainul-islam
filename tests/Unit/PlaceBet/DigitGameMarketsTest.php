<?php

declare(strict_types=1);

namespace Tests\Unit\PlaceBet;

use App\DTOs\LotteryGames\GameDefinition;
use App\Services\PlaceBet\Boards\DigitGameMarkets;
use PHPUnit\Framework\TestCase;

final class DigitGameMarketsTest extends TestCase
{
    public function test_a_bet_type_becomes_a_game_type_with_its_width_as_label_and_its_own_multiplier(): void
    {
        $options = DigitGameMarkets::options($this->definition([
            'exact_2d' => ['selection_digits' => 2, 'match_mode' => 'exact', 'payout_multiplier' => '90'],
            'exact_4d' => ['selection_digits' => 4, 'match_mode' => 'exact', 'payout_multiplier' => '5000'],
        ]));

        $this->assertSame(['exact_2d', 'exact_4d'], array_keys($options));
        $this->assertSame(['label' => '2D', 'digits' => 2, 'multiplier' => '90'], $options['exact_2d']);
        $this->assertSame(['label' => '4D', 'digits' => 4, 'multiplier' => '5000'], $options['exact_4d']);
    }

    public function test_bet_types_that_share_a_width_are_told_apart_by_their_match_mode(): void
    {
        $options = DigitGameMarkets::options($this->definition([
            'exact_3d' => ['selection_digits' => 3, 'match_mode' => 'exact', 'payout_multiplier' => '800'],
            'any_order_3d' => ['selection_digits' => 3, 'match_mode' => 'any_order', 'payout_multiplier' => '130'],
            'prefix_2d' => ['selection_digits' => 2, 'match_mode' => 'prefix', 'payout_multiplier' => '9'],
        ]));

        $this->assertSame('3D Exact', $options['exact_3d']['label']);
        $this->assertSame('3D Any Order', $options['any_order_3d']['label']);
        $this->assertSame('2D', $options['prefix_2d']['label'], 'a width used once keeps the plain label of the design');
    }

    public function test_a_bet_type_that_is_not_fully_configured_is_left_out_never_shown_with_an_invented_payout(): void
    {
        $options = DigitGameMarkets::options($this->definition([
            'exact_4d' => ['selection_digits' => 4, 'match_mode' => 'exact', 'payout_multiplier' => '5000'],
            'no_multiplier' => ['selection_digits' => 3, 'match_mode' => 'exact', 'payout_multiplier' => 'REQUIRED_INPUT'],
            'no_width' => ['selection_digits' => 'REQUIRED_INPUT', 'match_mode' => 'exact', 'payout_multiplier' => '100'],
            'blank_multiplier' => ['selection_digits' => 2, 'match_mode' => 'exact', 'payout_multiplier' => '  '],
        ]));

        $this->assertSame(['exact_4d'], array_keys($options));
    }

    public function test_a_game_whose_bet_types_are_all_unconfigured_offers_no_game_types(): void
    {
        $options = DigitGameMarkets::options($this->definition([
            'exact_4d' => ['selection_digits' => 'REQUIRED_INPUT', 'match_mode' => 'REQUIRED_INPUT', 'payout_multiplier' => 'REQUIRED_INPUT'],
        ]));

        $this->assertSame([], $options);
    }

    /**
     * @param  array<string, array<string, mixed>>  $betTypes
     */
    private function definition(array $betTypes): GameDefinition
    {
        return GameDefinition::fromConfig('speed_88', ['name' => 'Speed 88', 'bet_types' => $betTypes]);
    }
}
