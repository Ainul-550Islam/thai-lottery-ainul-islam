<?php

declare(strict_types=1);

/*
 * Place Bet game pages (see App\Support\PlaceBet\Games for the defaults).
 *
 * A game's pages open for betting only when it has a provider that returns an open draw:
 *
 *   'speed-88' => ['provider' => \App\Services\PlaceBet\Boards\Speed88Board::class],
 *
 * where the class implements App\Services\PlaceBet\PlaceBetBoardProvider. Without a provider the pages
 * still exist and show the same design, closed. Other overridable keys per game: name, logo
 * (file under public/images/gd), display_markets (the game types shown while no draw is open).
 */
return [
    'games' => [],

    /*
     * How often (in seconds, 10 to 300) an open Place Bet page asks GET /bet-state/{game} whether its draw is
     * still the open one: it also refreshes the balance, and a page whose draw has closed or been replaced stops
     * offering its slip. The page also asks right after a purchase and when the tab becomes visible again.
     */
    'state_interval' => (int) env('PLACE_BET_STATE_INTERVAL', 30),

    /*
     * Local preview of the pages of games that have no provider yet.
     *
     * PLACE_BET_PREVIEW=true in .env gives those games a sample draw, so the number grid, Quick Pick, bet amount
     * and bet slip can all be tried on every game page and game-type page. The sample draw has no id: Confirm Bet
     * stays off and nothing is sent to the purchase route. Turning it on in production throws on purpose.
     */
    'preview' => [
        'enabled' => (bool) env('PLACE_BET_PREVIEW', false),
    ],
];
