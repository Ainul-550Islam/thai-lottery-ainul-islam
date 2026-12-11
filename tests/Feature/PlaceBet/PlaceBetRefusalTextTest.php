<?php

declare(strict_types=1);

namespace Tests\Feature\PlaceBet;

use App\Services\PlaceBet\PlaceBetRefusalText;
use Tests\TestCase;

final class PlaceBetRefusalTextTest extends TestCase
{
    public function test_a_lane_message_about_the_players_own_input_is_shown_as_the_lane_wrote_it(): void
    {
        foreach (['game_number_invalid', 'stake_not_positive', 'stake_below_minimum', 'stake_above_maximum'] as $code) {
            $this->assertSame('Fix this entry.', PlaceBetRefusalText::forLaneRefusal($code, 'Fix this entry.'));
        }
    }

    public function test_any_other_lane_refusal_becomes_a_sentence_for_a_player_and_never_the_lane_text(): void
    {
        $text = PlaceBetRefusalText::forLaneRefusal('game_liability_exceeded', 'Game "speed_88" breached max_liability_per_number.');

        $this->assertSame((string) trans('placebet.refusal_game_liability_exceeded'), $text);
        $this->assertStringNotContainsString('speed_88', $text);
        $this->assertStringNotContainsString('max_liability', $text);
    }

    public function test_a_lane_code_without_a_sentence_falls_back_to_the_generic_slip_refused_text(): void
    {
        $this->assertSame(
            (string) trans('player.bet_slip_refused'),
            PlaceBetRefusalText::forLaneRefusal('game_a_code_from_the_future', 'internal detail'),
        );
    }

    public function test_a_report_for_the_browser_rewrites_only_the_lines_the_lane_refused(): void
    {
        $report = [
            'requested' => 3,
            'items' => [
                ['index' => 0, 'outcome' => 'refused', 'reason' => 'Game "speed_88" is over its cap.', 'reason_code' => 'game_liability_exceeded'],
                ['index' => 1, 'outcome' => 'refused', 'reason' => 'Your balance is too low.', 'reason_code' => 'bet_purchase_insufficient_balance'],
                ['index' => 2, 'outcome' => 'purchased', 'reason' => null, 'reason_code' => null],
            ],
        ];

        $safe = PlaceBetRefusalText::forBrowser($report);

        $this->assertSame((string) trans('placebet.refusal_game_liability_exceeded'), $safe['items'][0]['reason']);
        $this->assertSame('game_liability_exceeded', $safe['items'][0]['reason_code']);
        $this->assertSame('Your balance is too low.', $safe['items'][1]['reason'], 'a refusal of the existing purchase pipeline already speaks to a player');
        $this->assertNull($safe['items'][2]['reason']);
    }
}
