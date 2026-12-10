<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

use App\Models\Ticket;
use App\Models\TicketShareLink;
use App\Models\User;

/**
 * What the PUBLIC share page may show about a ticket: game, draw date, selected numbers and the status key, nothing else. The row comes
 * from the same projection the owner's details page uses (without minting a QR code), and everything not on this list is dropped here:
 * no owner, no ticket id, no price, no prize amount, no QR, no urls.
 */
class SharedTicketPresenter
{
    /**
     * @return array{game: string, tone: string, number: string, numbers: list<array{market: string, number: string}>, drawAt: ?string, status: string}|null
     */
    public function present(TicketShareLink $link): ?array
    {
        $owner = User::query()->find($link->user_id);
        $number = Ticket::query()->whereKey($link->ticket_id)->value('ticket_number');

        if (! $owner instanceof User || ! is_string($number) || $number === '') {
            return null;
        }

        $row = PlayerTicketCenterService::wired()->ticketRow($owner, $number);

        if ($row === null) {
            return null;
        }

        $numbers = [];

        foreach (is_array($row['numbers'] ?? null) ? $row['numbers'] : [] as $n) {
            if (is_array($n)) {
                $numbers[] = ['market' => (string) ($n['market'] ?? ''), 'number' => (string) ($n['number'] ?? '')];
            }
        }

        return [
            'game' => (string) ($row['game'] ?? ''),
            'tone' => (string) ($row['tone'] ?? 'blue'),
            'number' => (string) ($row['number'] ?? ''),
            'numbers' => $numbers,
            'drawAt' => isset($row['drawAt']) ? (string) $row['drawAt'] : null,
            'status' => (string) ($row['status'] ?? ''),
        ];
    }
}
