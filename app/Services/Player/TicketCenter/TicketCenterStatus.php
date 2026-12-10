<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

/**
 * Maps what the database knows about a ticket onto the five statuses the My Tickets Center renders
 * (valid | winning | not_winning | pending | cancelled).
 *
 * The persisted vocabularies are TicketStatus (pending, confirmed, cancelled, expired) and
 * DrawStatus (scheduled, open, closed, drawing, result_published, completed, cancelled). Neither has
 * a "winning" or "not winning" state, because a win is a property of the ticket's BETS. The single
 * definition of a win in this code base is MyBetsQueryService::winningScope(): bet status = won AND
 * actual_payout > 0. This class receives that fact as $hasPaidWin and adds nothing to it.
 *
 *   ticket cancelled | expired                      -> cancelled
 *   ticket pending (or any status not listed here)  -> pending     (not confirmed, so nothing can be claimed)
 *   ticket confirmed, a bet won and was paid        -> winning     (whatever the draw status says: chunked
 *                                                                   settlement pays winners before the
 *                                                                   draw reaches "completed")
 *   ticket confirmed, draw completed                -> not_winning (settled and nothing was paid)
 *   ticket confirmed, draw cancelled                -> cancelled   (a cancelled draw refunds its bets)
 *   ticket confirmed, draw scheduled/open/closed/drawing -> valid  (in play, the result is still ahead)
 *   ticket confirmed, draw result_published         -> pending     (the result is out, settlement has not
 *                                                                   finished, so "not winning" would be a guess)
 *   ticket confirmed, draw missing or unknown       -> pending     (never claim a verdict without a known draw)
 *
 * The lists below are public so that the SQL used for the stat counters (PlayerTicketCenterService)
 * is built from the very same lists as this mapper and the two cannot drift apart.
 *
 * No framework dependency: unit-testable with plain PHP.
 */
final class TicketCenterStatus
{
    public const VALID = 'valid';

    public const WINNING = 'winning';

    public const NOT_WINNING = 'not_winning';

    public const PENDING = 'pending';

    public const CANCELLED = 'cancelled';

    /** TicketStatus values. */
    public const TICKET_CONFIRMED = 'confirmed';

    public const TICKET_CANCELLED = ['cancelled', 'expired'];

    /** DrawStatus values for which a confirmed ticket is still in play. */
    public const DRAW_IN_PLAY = ['scheduled', 'open', 'closed', 'drawing'];

    /** DrawStatus value after which a confirmed ticket with no paid win is not winning. */
    public const DRAW_SETTLED = 'completed';

    /** DrawStatus value that refunds the draw's bets. */
    public const DRAW_CANCELLED = 'cancelled';

    /**
     * Draw statuses this mapper recognises. A draw outside this list (or no draw at all) leaves a
     * confirmed ticket pending.
     *
     * @return list<string>
     */
    public static function knownDrawStatuses(): array
    {
        return [...self::DRAW_IN_PLAY, self::DRAW_SETTLED, self::DRAW_CANCELLED];
    }

    /**
     * Ticket statuses this mapper recognises. Anything else is pending.
     *
     * @return list<string>
     */
    public static function knownTicketStatuses(): array
    {
        return [self::TICKET_CONFIRMED, ...self::TICKET_CANCELLED];
    }

    /**
     * The "history" tab: the ticket is no longer live. Either it was cancelled or expired, or its draw
     * is final (completed or cancelled). It mirrors TicketStatus / DrawStatus::isFinal().
     *
     * @return list<string>
     */
    public static function historyDrawStatuses(): array
    {
        return [self::DRAW_SETTLED, self::DRAW_CANCELLED];
    }

    /**
     * @param  string  $ticketStatus  TicketStatus value
     * @param  string|null  $drawStatus  DrawStatus value, or null when the draw is missing
     * @param  bool  $hasPaidWin  at least one bet of the ticket is won with actual_payout > 0
     */
    public static function resolve(string $ticketStatus, ?string $drawStatus, bool $hasPaidWin): string
    {
        if (in_array($ticketStatus, self::TICKET_CANCELLED, true)) {
            return self::CANCELLED;
        }

        if ($ticketStatus !== self::TICKET_CONFIRMED) {
            return self::PENDING;
        }

        if ($hasPaidWin) {
            return self::WINNING;
        }

        if ($drawStatus === self::DRAW_SETTLED) {
            return self::NOT_WINNING;
        }

        if ($drawStatus === self::DRAW_CANCELLED) {
            return self::CANCELLED;
        }

        if ($drawStatus !== null && in_array($drawStatus, self::DRAW_IN_PLAY, true)) {
            return self::VALID;
        }

        return self::PENDING;
    }
}
