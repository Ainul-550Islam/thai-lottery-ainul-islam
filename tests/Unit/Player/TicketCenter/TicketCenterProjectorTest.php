<?php

declare(strict_types=1);

namespace Tests\Unit\Player\TicketCenter;

use App\Services\Player\TicketCenter\TicketCenterProjector;
use PHPUnit\Framework\TestCase;

final class TicketCenterProjectorTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function facts(array $override = []): array
    {
        return array_replace_recursive([
            'ticket_number' => 'TK-0123456789AB',
            'status' => 'confirmed',
            'total_amount' => '200.00',
            'currency_symbol' => '฿',
            'purchased_at' => '2026-11-20T10:30:00+07:00',
            'draw' => [
                'status' => 'open',
                'scheduled_at' => '2026-12-01T16:30:00+07:00',
                'type' => '3d',
                'type_label' => '3D Draw',
                'game_name' => null,
            ],
            'bets' => [
                [
                    'type' => '3d',
                    'type_label' => '3D Bet',
                    'status' => 'active',
                    'actual_payout' => '0.00',
                    'items' => [['number' => '007', 'position' => null]],
                ],
            ],
        ], $override);
    }

    public function test_a_live_ticket_is_valid_and_carries_only_stored_facts(): void
    {
        $row = TicketCenterProjector::ticket($this->facts(), '/tickets/TK-0123456789AB');

        $this->assertSame('TK-0123456789AB', $row['id']);
        $this->assertSame('007', $row['number'], 'leading zeros must survive');
        $this->assertSame('3D Draw', $row['game']);
        $this->assertSame('purple', $row['tone']);
        $this->assertSame('2026-12-01T16:30:00+07:00', $row['drawAt']);
        $this->assertSame('2026-11-20T10:30:00+07:00', $row['purchasedAt']);
        $this->assertSame('200.00', $row['price']);
        $this->assertSame('0.00', $row['prize']);
        $this->assertSame('valid', $row['status']);
        $this->assertSame('/tickets/TK-0123456789AB', $row['url']);
        $this->assertSame('฿', $row['currency']);

        // Nothing the server cannot back up: no QR, no download link, no issuer.
        foreach (['qr', 'downloadUrl', 'issuer', 'numbers'] as $absent) {
            $this->assertArrayNotHasKey($absent, $row);
        }
    }

    public function test_the_prize_is_the_exact_sum_of_paid_winning_bets_only(): void
    {
        $facts = $this->facts([
            'draw' => ['status' => 'completed'],
            'bets' => [
                ['status' => 'won', 'actual_payout' => '0.10', 'items' => [['number' => '123', 'position' => null]]],
                ['status' => 'won', 'actual_payout' => '0.20', 'items' => [['number' => '456', 'position' => null]]],
                ['status' => 'lost', 'actual_payout' => '999.00', 'items' => [['number' => '789', 'position' => null]]],
            ],
        ]);

        $row = TicketCenterProjector::ticket($facts, '/t');

        $this->assertSame('0.30', $row['prize'], '0.1 + 0.2 must be exactly 0.30 (no float drift)');
        $this->assertSame('winning', $row['status']);
    }

    public function test_a_won_bet_with_a_zero_payout_is_not_a_win(): void
    {
        $facts = $this->facts([
            'draw' => ['status' => 'completed'],
            'bets' => [['status' => 'won', 'actual_payout' => '0.00']],
        ]);

        $row = TicketCenterProjector::ticket($facts, '/t');

        $this->assertSame('not_winning', $row['status']);
        $this->assertSame('0.00', $row['prize']);
    }

    public function test_status_follows_the_ticket_and_draw_state(): void
    {
        $cases = [
            'pending' => [['status' => 'pending'], 'pending'],
            'cancelled' => [['status' => 'cancelled'], 'cancelled'],
            'result published, not settled' => [['draw' => ['status' => 'result_published']], 'pending'],
            'settled, no win' => [['draw' => ['status' => 'completed']], 'not_winning'],
        ];

        foreach ($cases as $label => [$override, $expected]) {
            $this->assertSame($expected, TicketCenterProjector::ticket($this->facts($override), '/t')['status'], $label);
        }
    }

    public function test_numbers_are_listed_with_their_market_in_order_and_only_on_request(): void
    {
        $facts = $this->facts([
            'bets' => [
                ['type' => '3d', 'type_label' => '3D Bet', 'items' => [['number' => '123', 'position' => null], ['number' => '007', 'position' => null]]],
            ],
        ]);
        $facts['bets'][] = [
            'type' => 'tod', 'type_label' => 'Tod Bet', 'status' => 'active', 'actual_payout' => '0.00',
            'items' => [['number' => '321', 'position' => 'front']],
        ];

        $list = TicketCenterProjector::ticket($facts, '/t');
        $detail = TicketCenterProjector::ticket($facts, '/t', withNumbers: true);

        $this->assertArrayNotHasKey('numbers', $list);
        $this->assertSame('123', $list['number'], 'the thumbnail shows the first selected number');
        $this->assertSame(
            [
                ['market' => '3D Bet', 'number' => '123'],
                ['market' => '3D Bet', 'number' => '007'],
                ['market' => 'Tod Bet · front', 'number' => '321'],
            ],
            $detail['numbers'],
        );
    }

    public function test_game_name_falls_back_from_configured_name_to_draw_type_to_bet_type(): void
    {
        $named = $this->facts(['draw' => ['game_name' => 'Speed 88']]);
        $this->assertSame('Speed 88', TicketCenterProjector::ticket($named, '/t')['game']);

        $typed = $this->facts();
        $this->assertSame('3D Draw', TicketCenterProjector::ticket($typed, '/t')['game']);

        $noDraw = $this->facts();
        $noDraw['draw'] = null;
        $row = TicketCenterProjector::ticket($noDraw, '/t');
        $this->assertSame('3D Bet', $row['game']);
        $this->assertNull($row['drawAt'], 'a missing draw is reported as missing, never guessed');
        $this->assertSame('pending', $row['status']);
    }

    public function test_an_unknown_market_has_no_tone_and_a_missing_symbol_has_no_currency(): void
    {
        $facts = $this->facts(['draw' => ['type' => 'quiz', 'type_label' => null], 'currency_symbol' => null]);
        $facts['bets'][0]['type'] = 'quiz';
        $facts['bets'][0]['type_label'] = null;

        $row = TicketCenterProjector::ticket($facts, '/t');

        $this->assertArrayNotHasKey('tone', $row);
        $this->assertArrayNotHasKey('currency', $row);
    }

    public function test_dec_normalises_database_amounts_exactly(): void
    {
        $this->assertSame('1250.50', TicketCenterProjector::dec('1250.5'));
        $this->assertSame('1250.50', TicketCenterProjector::dec(1250.5), 'SQLite hands back floats');
        $this->assertSame('7.00', TicketCenterProjector::dec(7));
        $this->assertSame('12.34', TicketCenterProjector::dec(' 12.349 '));
        $this->assertSame('0.00', TicketCenterProjector::dec(null));
        $this->assertSame('0.00', TicketCenterProjector::dec('1e3'), 'exponent notation is not a stored decimal');
        $this->assertSame('0.00', TicketCenterProjector::dec('abc'));
        $this->assertSame('-5.00', TicketCenterProjector::dec('-5'));
    }

    public function test_sum_decimal_is_exact(): void
    {
        $this->assertSame('0.00', TicketCenterProjector::sumDecimal([]));
        $this->assertSame('300.30', TicketCenterProjector::sumDecimal(['100.10', '200.20']));
        $this->assertSame(
            '99999999999999.99',
            TicketCenterProjector::sumDecimal(['99999999999999.98', '0.01']),
            'amounts beyond float precision stay exact',
        );
    }

    public function test_delta_is_null_without_a_baseline_and_a_whole_percent_otherwise(): void
    {
        $this->assertNull(TicketCenterProjector::delta(5, 0));
        $this->assertNull(TicketCenterProjector::delta(0, 0));
        $this->assertSame(0, TicketCenterProjector::delta(4, 4));
        $this->assertSame(150, TicketCenterProjector::delta(5, 2));
        $this->assertSame(-50, TicketCenterProjector::delta(1, 2));
        $this->assertSame(-67, TicketCenterProjector::delta(1, 3));
        $this->assertSame(-100, TicketCenterProjector::delta(0, 7));
    }
}
