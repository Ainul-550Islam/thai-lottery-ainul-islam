<?php

declare(strict_types=1);

namespace App\Http\Controllers\Player;

use App\Enums\Currency;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\PlayerWebController;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Finance\Money;
use App\Services\PlaceBet\PlaceBetPages;
use App\Services\PlaceBet\PlaceBetState;
use App\Support\PlaceBet\Games;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * GET /bet-state/{game}: the live state of one Place Bet page (see PlaceBetState for what it is for).
 *
 * Read-only: it moves no money, reserves nothing and changes nothing. It answers from the SAME sources the page
 * itself was rendered from, so the state and the page cannot disagree:
 *  - a digit game (Speed 88, Lao-Hanoi 4D, PCSO 6D): PlaceBetPages::board(), i.e. the digit-game lane's nine
 *    gates and its draw for placement;
 *  - GLO L6: the data PlayerWebController::betSlip() gives its view (the controller is asked, not copied).
 *
 * The player is the session's. Nothing in the query string or body is read.
 */
final class PlaceBetStateController extends Controller
{
    public function __construct(private readonly PlaceBetPages $pages) {}

    public function show(Request $request, string $game): JsonResponse
    {
        $games = Games::all();

        if (! array_key_exists($game, $games)) {
            throw new NotFoundHttpException(sprintf('There is no Place Bet page for the game "%s".', $game));
        }

        if (! $request->user() instanceof User) {
            return response()->json([
                'success' => false,
                'message' => (string) trans('player.auth_required_bet'),
            ], 401);
        }

        $board = $game === Games::DEFAULT_SLUG
            ? PlaceBetState::boardFromViewData(app(PlayerWebController::class)->betSlip($request)->getData())
            : $this->pages->board($games[$game], $request);

        $currency = $board['bettingCurrency'] ?? null;
        $wallet = $board['wallet'] ?? null;

        // The same expression the page prints its balance with, so the two can never show different numbers.
        $balance = $currency instanceof Currency && $wallet instanceof Wallet && $wallet->currency instanceof Currency && $wallet->currency === $currency
            ? Money::of($wallet->getAvailableBalance(), $currency)->format()
            : null;

        $state = PlaceBetState::build(
            $games[$game],
            $board,
            Carbon::now(),
            $balance,
            $currency instanceof Currency ? $currency->value : null,
            Games::purchaseUrl($game) !== null,
            static fn (string $key, string $default): string => Lang::has('placebet.'.$key) ? (string) __('placebet.'.$key) : $default,
        );

        return response()
            ->json(['success' => true, 'data' => $state])
            ->header('Cache-Control', 'no-store, private');
    }
}
