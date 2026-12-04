<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\DrawsHistoryController;
use App\Http\Controllers\Api\V1\DrawsResultsController;
use App\Http\Controllers\Web\PlayerDrawsHistoryController;
use App\Http\Controllers\Web\PlayerDrawsResultsController;
use App\Http\Controllers\Web\PlayerGameDrawController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Draws & Results page lane
|--------------------------------------------------------------------------
|
| WHY THIS FILE EXISTS RATHER THAN MORE LINES IN routes/web.php AND api.php
| Both of those belong to other lanes in this build. Everything this page needs is
| here, loaded by DrawsResultsServiceProvider, so the whole surface can be read in
| one screen and removed in one file (the same arrangement as
| routes/public_services.php).
|
| NO CLASH WITH /draws/{id}
| Everything lives under /draws-results, a different first segment from the
| existing /draws and /draws/{id}, so neither route can swallow the other whatever
| order the files are loaded in.
|
*/

// Player web: the page itself and its same-origin JSON refresh. The same
// ['auth', 'auth.session'] floor as the existing /draws route.
Route::middleware(['web', 'auth', 'auth.session'])->group(function (): void {
    Route::get('/draws-results', [PlayerDrawsResultsController::class, 'show'])
        ->name('player.draws-results');

    Route::get('/draws-results/state', [DrawsResultsController::class, 'state'])
        ->middleware('throttle:draws-results')
        ->name('player.draws-results.state');

    // Results History for all four lotteries (and its same-origin JSON).
    Route::get('/draws-results/history', [PlayerDrawsHistoryController::class, 'show'])
        ->name('player.draws-results.history');

    Route::get('/draws-results/history/data', [DrawsHistoryController::class, 'index'])
        ->middleware('throttle:draws-results')
        ->name('player.draws-results.history.data');

    // The detail page of one published digit-game draw. {game} is a page key, never a
    // free game code; {draw} is a draw number, restricted to the characters one can contain.
    Route::get('/draws-results/games/{game}/{draw}', [PlayerGameDrawController::class, 'show'])
        ->where('game', 's88|lao')
        ->where('draw', '[A-Za-z0-9._-]{1,64}')
        ->name('player.draws-results.game-draw');
});

// Token API: the same state for the mobile app and other clients. The same
// ['auth:sanctum', 'active'] floor as the digit-game results it draws on.
Route::middleware('api')->prefix('api/v1')->name('api.v1.')->group(function (): void {
    Route::get('/draws-results', [DrawsResultsController::class, 'state'])
        ->middleware(['auth:sanctum', 'active', 'throttle:draws-results'])
        ->name('draws-results.index');

    Route::get('/draws-results/history', [DrawsHistoryController::class, 'index'])
        ->middleware(['auth:sanctum', 'active', 'throttle:draws-results'])
        ->name('draws-results.history');
});
