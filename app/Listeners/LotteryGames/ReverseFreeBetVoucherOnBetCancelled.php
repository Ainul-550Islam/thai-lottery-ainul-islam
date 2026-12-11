<?php

declare(strict_types=1);

namespace App\Listeners\LotteryGames;

use App\Events\BetCancelled;
use App\Services\LotteryGames\FreeBetFundingAdapter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Give a free-bet voucher back when the bet it paid for is cancelled.
 *
 * WHY THIS EXISTS
 * BetPurchaseService spends the voucher when the bet is bought and gives it back if the
 * purchase itself fails. Nothing handed it back when a bet that HAD been bought was
 * cancelled afterwards, so a cancelled free bet burned the voucher. The cancellation
 * already takes the promotional funding back out of the wallet (BetCancellationService),
 * so without this listener the player would end with neither the stake nor the voucher.
 *
 * THE KEY IS THE ONE THE VOUCHER WAS SPENT UNDER
 * The spend used the purchase's own idempotency key, which is stored on the bet. Reusing
 * it makes the reversal idempotent: a listener that runs twice reverses once.
 *
 * A FAILURE HERE IS REPORTED, NEVER THROWN
 * The cancellation has committed and nothing the listener does can undo it. A voucher that
 * could not be returned is an operator task, and the log line carries both identifiers.
 * That failure direction is also the safe one: the voucher stays spent, no cash was paid.
 *
 * ORDERING
 * ReleaseExposureOnBetCancelled releases the operator's liability. This listener never
 * throws, so the release does not depend on whether it ran first.
 *
 * Registered by event discovery like the other BetCancelled listeners; do NOT also add it
 * to EventServiceProvider::$listen (that registers it twice).
 */
final class ReverseFreeBetVoucherOnBetCancelled
{
    public function __construct(private readonly FreeBetFundingAdapter $funding) {}

    public function handle(BetCancelled $event): void
    {
        $bet = $event->bet;

        // Only a free-bet bet carries a voucher. Every other bet returns here at once.
        if ((string) $bet->getAttribute('funding_source') !== 'free_bet') {
            return;
        }

        $voucherId = $bet->getAttribute('free_bet_voucher_id');
        $key = (string) $bet->getAttribute('idempotency_key');

        if ($voucherId === null || $voucherId === '' || trim($key) === '') {
            Log::error('lottery_games.free_bet_voucher_reverse_skipped', [
                'bet_id' => $bet->getKey(),
                'user_id' => $bet->getAttribute('user_id'),
                'reason' => 'the cancelled free bet does not carry its voucher id or purchase key; the voucher must be returned by hand',
            ]);

            return;
        }

        try {
            $this->funding->reverse((int) $bet->getAttribute('user_id'), (string) $voucherId, $key);

            Log::info('lottery_games.free_bet_voucher_reversed', [
                'bet_id' => $bet->getKey(),
                'voucher_id' => (string) $voucherId,
                'reason' => $event->reason,
            ]);
        } catch (Throwable $e) {
            Log::error('lottery_games.free_bet_voucher_reverse_failed', [
                'bet_id' => $bet->getKey(),
                'user_id' => $bet->getAttribute('user_id'),
                'voucher_id' => (string) $voucherId,
                'reason' => $event->reason,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
