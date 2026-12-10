<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

use App\Models\TicketSave;
use Illuminate\Database\QueryException;

/** Saves / un-saves a player's own ticket (ownership is checked by the caller). Both calls are idempotent. */
final class TicketSaveService
{
    public function save(int $userId, int $ticketId): void
    {
        try {
            TicketSave::query()->firstOrCreate(['user_id' => $userId, 'ticket_id' => $ticketId]);
        } catch (QueryException $e) {
            // a double click raced itself and the unique key refused the second row: the ticket is saved either way
            if (! in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                throw $e;
            }
        }
    }

    /** @return int how many rows were removed (0 when it was not saved) */
    public function unsave(int $userId, int $ticketId): int
    {
        return TicketSave::query()->where('user_id', $userId)->where('ticket_id', $ticketId)->delete();
    }

    public function isSaved(int $userId, int $ticketId): bool
    {
        return TicketSave::query()->where('user_id', $userId)->where('ticket_id', $ticketId)->exists();
    }
}
