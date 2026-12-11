<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Responses\ApiResponse;
use App\Models\Draw;
use App\Services\LotteryGames\GameRegistry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the generic purchase endpoints away from the draws of the digit-game lane.
 *
 * The digit games (Speed 88, Lao-Hanoi 4D ...) keep their draws in the same `draws` table as every other game,
 * tagged by `game_type`. They are bought through GameBetPlacementService, which applies the lane's nine gates and
 * reserves liability per number before anything is charged. The generic purchase endpoints
 * (POST /bets/purchase, /bets/purchase-bulk, /bets/permutations/purchase) take a `draw_id` from the client and know
 * none of that, so pointed at a lane draw they would sell a bet the lane never admitted and never reserved.
 *
 * This middleware refuses that: when the posted draw belongs to a lane game the request is answered 422 before it
 * reaches the controller, and the response names the game so a client knows where to buy. A draw of any other game,
 * an absent draw id and an unknown draw id all pass through untouched (the endpoint's own validation answers them).
 *
 * It costs one indexed single-column read per purchase request and changes nothing for GLO L6 or any other game.
 */
final class RejectLaneDrawOnGenericPurchase
{
    public function __construct(private readonly GameRegistry $games) {}

    public function handle(Request $request, Closure $next): Response
    {
        $drawId = (int) $request->input('draw_id', 0);

        if ($drawId > 0) {
            $gameType = Draw::query()->whereKey($drawId)->value('game_type');

            if ($gameType !== null && in_array((string) $gameType, $this->games->codes(), true)) {
                return ApiResponse::error(
                    'draw_belongs_to_a_game',
                    'This draw belongs to a digit game and is bought through that game\'s own endpoint.',
                    422,
                    ['game_code' => (string) $gameType],
                );
            }
        }

        return $next($request);
    }
}
