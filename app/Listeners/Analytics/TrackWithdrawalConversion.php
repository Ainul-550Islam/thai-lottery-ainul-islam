<?php

declare(strict_types=1);

namespace App\Listeners\Analytics;

use App\Enums\QueueName;
use App\Events\WithdrawalStatusUpdated;
use App\Services\Analytics\ConversionTracker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Record a withdrawal request as a marketing event (D3).
 *
 * WHY MEASURE MONEY GOING OUT
 * Because the ratio of deposits to withdrawals is the clearest early signal of
 * a problem: a channel that brings players who deposit once and withdraw
 * immediately is not the same business as one that brings players who stay.
 * Without this event the funnel simply stops at the deposit and the difference
 * is invisible.
 *
 * THIS IS A REQUEST, NOT A PAYOUT
 * The event fires when the withdrawal is requested. It is deliberately NOT
 * tied to the payout completing, because the player's decision — the thing
 * worth measuring — has already been made at request time.
 *
 * ONE WITHDRAWAL, ONE CONVERSION
 * WithdrawalStatusUpdated fires on EVERY status change (Pending, UnderReview,
 * Approved, Processing, Completed...), and this listener used to turn each of
 * them into a `withdrawal_requested` event with the same transaction_id. GA4
 * de-duplicates transaction_id for purchases, not for custom events, so one
 * withdrawal that moved through five states would have been counted five times.
 * The Withdrawal row is created Pending and the observer only publishes on
 * update, so the first status change is the earliest moment this lane sees the
 * request; later changes are ignored through an atomic once-per-withdrawal key.
 * The key is taken only while analytics is on, so a withdrawal that moved while
 * measurement was off can still be counted by its next change after it is
 * switched on.
 */
final class TrackWithdrawalConversion implements ShouldQueue
{
    /** How long a withdrawal stays remembered as already counted. */
    private const COUNTED_FOR_DAYS = 90;

    /** @var int */
    public $tries = 1;

    public function __construct(
        private readonly ConversionTracker $tracker,
    ) {}

    /**
     * The notifications lane is the lowest-priority queue QueueName declares and every
     * worker consumes. This listener referenced a `QueueName::Analytics` case that does
     * not exist; while BetPlaced / DepositStatusUpdated / WithdrawalStatusUpdated were
     * never dispatched that was invisible, and the moment the money chain started
     * publishing it became a fatal error inside the save that moved the money.
     */
    public function viaQueue(): string
    {
        return QueueName::Notifications->value;
    }

    public function handle(WithdrawalStatusUpdated $event): void
    {
        try {
            if (! $this->tracker->enabled()) {
                return;
            }

            $withdrawal = $event->withdrawal;

            if (! Cache::add(
                'analytics:withdrawal_requested:'.$withdrawal->getKey(),
                1,
                now()->addDays(self::COUNTED_FOR_DAYS),
            )) {
                return;
            }

            // `currency` and `method` are enums on the model and the reference column is
            // `reference_number`; see TrackBetConversion for why the old (string) casts
            // never got as far as the tracker.
            $this->tracker->withdrawalRequested(
                amount: (float) $withdrawal->amount,
                currency: ConversionTracker::text($withdrawal->currency),
                reference: ConversionTracker::text($withdrawal->reference_number),
                method: ConversionTracker::text($withdrawal->method),
                playerRef: $this->tracker->playerRef($withdrawal->user_id),
            );
        } catch (Throwable) {
            // Swallowed: see the job docblock.
        }
    }
}
