<?php

declare(strict_types=1);

namespace Tests\Unit\Player\TicketCenter;

use App\Services\Player\TicketCenter\TicketCenterStatus;
use PHPUnit\Framework\TestCase;

final class TicketCenterStatusTest extends TestCase
{
    public function test_resolve_covers_every_ticket_and_draw_state(): void
    {
        // label => [ticket status, draw status, has paid win, expected]
        $cases = [
            'cancelled ticket' => ['cancelled', 'open', false, 'cancelled'],
            'expired ticket' => ['expired', 'completed', false, 'cancelled'],
            'cancelled beats a paid win' => ['cancelled', 'completed', true, 'cancelled'],
            'pending ticket' => ['pending', 'open', false, 'pending'],
            'unknown ticket status is pending, never valid' => ['frozen', 'open', false, 'pending'],

            'confirmed, draw scheduled' => ['confirmed', 'scheduled', false, 'valid'],
            'confirmed, draw open' => ['confirmed', 'open', false, 'valid'],
            'confirmed, draw closed' => ['confirmed', 'closed', false, 'valid'],
            'confirmed, draw drawing' => ['confirmed', 'drawing', false, 'valid'],

            'confirmed, result published but not settled' => ['confirmed', 'result_published', false, 'pending'],
            'confirmed, settled, nothing paid' => ['confirmed', 'completed', false, 'not_winning'],
            'confirmed, draw cancelled (bets refunded)' => ['confirmed', 'cancelled', false, 'cancelled'],

            'paid win while draw still completing (chunked settlement)' => ['confirmed', 'result_published', true, 'winning'],
            'paid win, settled' => ['confirmed', 'completed', true, 'winning'],

            'draw missing' => ['confirmed', null, false, 'pending'],
            'draw status not known to this mapper' => ['confirmed', 'archived', false, 'pending'],
        ];

        foreach ($cases as $label => [$ticket, $draw, $win, $expected]) {
            $this->assertSame($expected, TicketCenterStatus::resolve($ticket, $draw, $win), $label);
        }
    }

    public function test_status_vocabulary_is_exactly_what_the_front_end_knows(): void
    {
        // resources/js/gold-tickets.js STATUS keys.
        $this->assertSame(
            ['valid', 'winning', 'not_winning', 'pending', 'cancelled'],
            [
                TicketCenterStatus::VALID,
                TicketCenterStatus::WINNING,
                TicketCenterStatus::NOT_WINNING,
                TicketCenterStatus::PENDING,
                TicketCenterStatus::CANCELLED,
            ],
        );
    }

    public function test_lists_used_by_the_sql_counters_agree_with_the_mapper(): void
    {
        // Every draw status the mapper decides on is in knownDrawStatuses(); anything else is pending.
        foreach (TicketCenterStatus::knownDrawStatuses() as $drawStatus) {
            $this->assertNotSame(
                TicketCenterStatus::PENDING,
                TicketCenterStatus::resolve('confirmed', $drawStatus, false),
                $drawStatus.' is known, so a confirmed ticket on it must not be pending',
            );
        }

        $this->assertSame(
            TicketCenterStatus::PENDING,
            TicketCenterStatus::resolve('confirmed', 'result_published', false),
        );
        $this->assertNotContains('result_published', TicketCenterStatus::knownDrawStatuses());

        // Every ticket status the mapper decides on is in knownTicketStatuses(); anything else is pending.
        $this->assertSame(['confirmed', 'cancelled', 'expired'], TicketCenterStatus::knownTicketStatuses());

        // History = the ticket can no longer change: cancelled / expired, or the draw is completed / cancelled.
        $this->assertSame(['completed', 'cancelled'], TicketCenterStatus::historyDrawStatuses());
        $this->assertSame(['cancelled', 'expired'], TicketCenterStatus::TICKET_CANCELLED);
    }
}
