<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

use App\Models\TicketShareLink;
use DateTimeImmutable;

/**
 * Creates, finds and revokes the public share links of a player's tickets. Ownership of the ticket is checked by the caller
 * (OwnedTicketLookup); every query here is scoped to the user id it is given.
 */
final class TicketShareService
{
    /** The player's live link for this ticket (the newest one), or null. */
    public function liveLink(int $userId, int $ticketId, ?DateTimeImmutable $now = null): ?TicketShareLink
    {
        $now ??= new DateTimeImmutable();

        return TicketShareLink::query()
            ->where('ticket_share_links.user_id', $userId)
            ->where('ticket_share_links.ticket_id', $ticketId)
            ->live($now)
            ->orderByDesc('ticket_share_links.id')
            ->first();
    }

    /**
     * Sharing a ticket that already has a live link returns that link (no second link, the lifetime is not changed: stop sharing
     * first to start over). Otherwise a new link is created, unless the player already created the daily maximum.
     *
     * @return array{link: TicketShareLink, created: bool}
     *
     * @throws TicketShareLimitExceeded
     */
    public function share(int $userId, int $ticketId, mixed $days = null, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();

        $live = $this->liveLink($userId, $ticketId, $now);

        if ($live !== null) {
            return ['link' => $live, 'created' => false];
        }

        $limit = max(1, (int) config('ticket_sharing.max_new_links_per_day', 50));
        $recent = TicketShareLink::query()
            ->where('ticket_share_links.user_id', $userId)
            ->where('ticket_share_links.created_at', '>=', $now->modify('-1 day'))
            ->count();

        if ($recent >= $limit) {
            throw new TicketShareLimitExceeded();
        }

        $link = TicketShareLink::query()->create([
            'user_id' => $userId,
            'ticket_id' => $ticketId,
            'token' => TicketShareRules::newToken(),
            'expires_at' => TicketShareRules::expiresAt($now, TicketShareRules::ttlDays($days, (int) config('ticket_sharing.ttl_days', 7))),
        ]);

        return ['link' => $link, 'created' => true];
    }

    /** Stops every live link of this ticket. Returns how many were live (0 when nothing was shared). */
    public function revoke(int $userId, int $ticketId, ?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable();

        return TicketShareLink::query()
            ->where('ticket_share_links.user_id', $userId)
            ->where('ticket_share_links.ticket_id', $ticketId)
            ->live($now)
            ->update(['revoked_at' => $now]);
    }

    /** The live link behind a public token, or null (malformed, unknown, revoked and expired are not told apart). */
    public function linkFor(string $token, ?DateTimeImmutable $now = null): ?TicketShareLink
    {
        if (! TicketShareRules::isWellFormedToken($token)) {
            return null;
        }

        return TicketShareLink::query()
            ->where('ticket_share_links.token', $token)
            ->live($now ?? new DateTimeImmutable())
            ->first();
    }

    public function recordView(TicketShareLink $link, ?DateTimeImmutable $now = null): void
    {
        TicketShareLink::query()
            ->whereKey($link->getKey())
            ->increment('views', 1, ['last_viewed_at' => $now ?? new DateTimeImmutable()]);
    }
}
