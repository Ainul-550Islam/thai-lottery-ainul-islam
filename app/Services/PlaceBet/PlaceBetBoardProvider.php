<?php

declare(strict_types=1);

namespace App\Services\PlaceBet;

use Illuminate\Http\Request;

/**
 * Supplies the data the Place Bet page needs for ONE game.
 *
 * A game's page stays closed (same design, inert controls) until a provider is registered for it
 * in config/place_bet.php and returns an open draw. The provider is the only place that knows how
 * that game's draws, markets and wallet are read; the page never invents any of it.
 */
interface PlaceBetBoardProvider
{
    /**
     * All six keys are required (use null / [] for "nothing"):
     *
     *  - bettingCurrency: \App\Enums\Currency|null   currency stakes are placed in
     *  - wallet:          mixed                      player's wallet in that currency, or null
     *  - openDraw:        object|null                needs ->id, ->draw_number, ->betting_close_at (Carbon|null);
     *                                                null means betting is not open
     *  - marketOptions:   array<string, array{label: string, digits: int, multiplier: int|float}>
     *  - lastResults:     list<array{draw_number: string, published_at: ?string, first_prize: ?string, bottom_two: ?string}>
     *  - liveFeed:        list<array{player: string, type: string, stake: string, when: string}>
     *
     * @return array<string, mixed>
     */
    public function board(Request $request): array;
}
