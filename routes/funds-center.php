<?php

declare(strict_types=1);

use App\Http\Controllers\Player\FundsCenterController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Deposit & Withdrawal Center
|--------------------------------------------------------------------------
|
| Add ONE line at the END of routes/web.php, OUTSIDE your other Route::group(...) blocks. This file brings its own
| 'auth' + 'auth.session' middleware, the 'player/funds' URL prefix and the 'player.funds.' name prefix:
|
|     require __DIR__ . '/funds-center.php';
|
| (If it were placed inside a group that already adds a 'player' prefix or a 'player.' name prefix, the URLs and route
| names would be doubled: player/player/funds, player.player.funds.*.)
|
| The route NAMES below are the ones the hub page and the sidebar already use
| (player.funds.index, player.funds.deposit.method, ... player.funds.support), so nothing else has to be edited.
| If you already have routes with these names, remove the old ones so the names are defined only once.
|
| Middleware (the same sets your existing player routes use in routes/web.php):
|   - every page:            auth, auth.session
|   - every money POST:      active, throttle:deposit / throttle:withdrawal, adult, legal.current
|   - add a bank account:    active, throttle:10,1       (it moves no money)
|   - send a support note:   throttle:contact-submit     (like POST /support - no 'active', so a blocked player can still write)
|
| (Changed.) Confirming a deposit - the slip upload / voucher link, POST deposit/payment - has its OWN hourly counter
| instead of sharing the 'deposit' one with "Proceed to Deposit" (POST deposit/start).
|
| Why: one deposit is TWO posts (start, then the slip). With both on the 'deposit' limiter (5 per hour) a player could
| finish only two deposits an hour, and - worse - a player who had already transferred the money and whose first slip
| photo was rejected (blurry, wrong crop) ran out of attempts after four tries and was locked out for up to an hour,
| while the slip may only be uploaded within slip_verification.max_age_minutes (30) of the transfer. The slip would
| expire and the player would be left with a paid transfer and no way to prove it except Support.
|
| What is kept: "Proceed to Deposit" stays on the 'deposit' limiter exactly as before, so the cap on how many deposits
| a player can OPEN per hour (security.rate_limits.deposit.max_per_hour, default 5, per player) is unchanged.
| The slip step is capped on its own, because every upload is a paid call to the slip-verification provider:
| funds_center.deposit_proof_per_hour (default 10) per player per hour.  The third argument of throttle:N,M,prefix gives
| the counter its own key; without it every route using throttle:N,M shares one counter per player.
|
*/
$depositProofPerHour = max(1, (int) config('funds_center.deposit_proof_per_hour', 10));

Route::middleware(['auth', 'auth.session'])
    ->prefix('player/funds')
    ->name('player.funds.')
    ->controller(FundsCenterController::class)
    ->group(function () use ($depositProofPerHour): void {
        Route::get('/', 'index')->name('index');
        Route::get('state', 'state')->name('state');

        // deposit  (the literal pages must be registered before the {method} page)
        Route::get('deposit/amount', 'depositAmount')->name('deposit.amount');
        // "Proceed to Deposit": creates (or re-opens) the real deposit, then redirects to deposit/payment?ref=<reference>
        Route::post('deposit/start', 'depositStart')
            ->middleware(['active', 'throttle:deposit', 'adult', 'legal.current'])
            ->name('deposit.start');
        Route::get('deposit/payment', 'depositPayment')->name('deposit.payment');
        // slip upload / TrueMoney voucher link: its own hourly counter (see the note at the top of this file)
        Route::post('deposit/payment', 'depositSubmit')
            ->middleware(['active', 'throttle:' . $depositProofPerHour . ',60,funds-deposit-proof', 'adult', 'legal.current'])
            ->name('deposit.submit');
        Route::get('deposit/{method}', 'depositMethod')->where('method', '[A-Za-z0-9-]+')->name('deposit.method');

        // withdrawal
        Route::get('withdraw', 'withdrawMethods')->name('withdraw.methods');
        Route::get('withdraw/accounts', 'withdrawAccounts')->name('withdraw.accounts');
        Route::post('withdraw/accounts', 'withdrawAccountStore')
            ->middleware(['active', 'throttle:10,1'])
            ->name('withdraw.accounts.store');
        Route::get('withdraw/request', 'withdrawRequest')->name('withdraw.request');
        Route::post('withdraw/request', 'withdrawSubmit')
            ->middleware(['active', 'throttle:withdrawal', 'adult', 'legal.current'])
            ->name('withdraw.submit');

        // history, information, support  (a history id is the reference number: DP-YYYYMMDD-... / WD-YYYYMMDD-...)
        Route::get('history', 'history')->name('history');
        Route::get('history/{id}', 'history')->where('id', '[A-Za-z0-9-]+')->name('history.show');
        Route::get('info', 'info')->name('info');
        Route::get('support', 'support')->name('support');
        Route::post('support', 'supportSend')
            ->middleware('throttle:contact-submit')
            ->name('support.send');
    });
