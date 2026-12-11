<?php

declare(strict_types=1);

use App\Http\Controllers\Player\PlaceBetGameController;
use App\Http\Controllers\Player\PlaceBetGamePurchaseController;
use App\Http\Controllers\Player\PlaceBetStateController;
use Illuminate\Support\Facades\Route;

/*
 * Place Bet routes: one page per game, one page per game type inside it, and the slip purchase of the digit games.
 *
 *   GET  /bet/speed-88                      Speed 88 (its first game type)
 *   GET  /bet/speed-88/exact-4d             Speed 88, one game type (the slug is the game's bet type key)
 *   GET  /bet/lao-hanoi-4d/...              Lao-Hanoi 4D
 *   GET  /bet/pcso-6d/...                   PCSO 6D
 *   GET  /bet/glo-l6[/<type>]               redirects to the existing player.bet page (?type=<type>)
 *   POST /bet/{game}/purchase               buy a slip of a digit game (JSON), see PlaceBetGamePurchaseController
 *   GET  /bet-state/{game}                  live state of a game's page (JSON): server clock, open draw, why it is
 *                                           closed, wallet balance; read by the page's poller, see PlaceBetStateController
 *
 * This file is required from routes/web.php INSIDE the authenticated player group that registers `player.bet`
 * (one `require` line next to it), so every route here carries that group's session and activity middleware. The
 * purchase route adds the same money-moving floor as `player.bets.purchase`: active account, bet throttle,
 * 18+ attestation and current legal consent.
 *
 * Without this file a digit-game page cannot send its slip anywhere, so it is shown closed (never open) and the
 * pages are reachable only as ?game=<game>&type=<type> on `player.bet`.
 */
Route::get('bet/{game}', [PlaceBetGameController::class, 'show'])
    ->where('game', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->name('player.bet.game');

Route::get('bet/{game}/{type}', [PlaceBetGameController::class, 'show'])
    ->where('game', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->where('type', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->name('player.bet.game.type');

Route::post('bet/{game}/purchase', [PlaceBetGamePurchaseController::class, 'store'])
    ->where('game', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->middleware(['active', 'throttle:bet', 'adult', 'legal.current'])
    ->name('player.bet.game.purchase');

// Read-only live state of a game's page, for every game including GLO L6. It sits beside the page routes, under a
// different first segment, so it can never be taken for a game-type page. The throttle only stops a runaway
// client: the page asks about twice a minute.
Route::get('bet-state/{game}', [PlaceBetStateController::class, 'show'])
    ->where('game', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->middleware('throttle:60,1')
    ->name('player.bet.game.state');
