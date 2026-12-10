<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

use App\Models\Ticket;
use App\Models\User;
use BackedEnum;

/** Finds a ticket of THIS player by its ticket_number (the same lookup the ticket details API uses): never another player's. */
final class OwnedTicketLookup
{
    public static function find(User $user, string $ticketNumber): ?Ticket
    {
        return Ticket::query()
            ->where('tickets.user_id', (int) $user->getKey())
            ->where('tickets.ticket_number', $ticketNumber)
            ->first();
    }

    public static function isCancelled(Ticket $ticket): bool
    {
        $status = $ticket->status;
        $status = $status instanceof BackedEnum ? $status->value : (string) $status;

        return in_array($status, TicketCenterStatus::TICKET_CANCELLED, true);
    }
}
