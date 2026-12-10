<?php

declare(strict_types=1);

namespace Tests\Poc;

use App\DTOs\LotteryGames\DigitBetSelection;
use App\Models\Bet;
use App\Services\LotteryGames\GameBetPlacementService;
use Tests\Support\LotteryGames\FakeFreeBetVoucherProvider;
use Tests\Support\LotteryGames\GameLaneTestCase;

/**
 * PoC tests for the free-bet lane. Each test asserts the SAFE property; a failure message starts with "WEAKNESS CONFIRMED:".
 *
 * Harness: the lane's own GameLaneTestCase (same one tests/Feature/LotteryGames/FreeBetFlowTest uses).
 */
final class FreeBetLaneWeaknessPocTest extends GameLaneTestCase
{
    private const VOUCHER = '987654';

    /**
     * P6 - target: GameBetPlacementService::place with funding_source=free_bet and the SHIPPED config
     * (lottery_games.funding.free_bet_provider = null). Safe property: the placement is refused, no bet row exists, the
     * wallet is untouched. (Route-level coverage is not part of this PoC: it drives the service the controller delegates to.)
     */
    public function test_poc_p6_a_free_bet_is_refused_with_the_shipped_config_and_nothing_moves(): void
    {
        $lane = $this->openLane('lane_game');
        $player = $this->player('1000.00');
        $this->limitFor($lane['draw'], '3d_direct', '123');

        $this->assertNull(config('lottery_games.funding.free_bet_provider'), 'this PoC is about the shipped default');

        $refused = false;
        try {
            app(GameBetPlacementService::class)->place(
                userId: (int) $player['user']->getKey(),
                selection: new DigitBetSelection('lane_game', '3d_direct', '123', '10.00'),
                drawId: (int) $lane['draw']->getKey(),
                idempotencyKey: $this->key('poc-p6'),
                voucherId: self::VOUCHER,
                fundingSource: 'free_bet',
            );
        } catch (\Throwable) {
            $refused = true;
        }

        $this->assertTrue($refused, 'WEAKNESS CONFIRMED: a free-bet placement was accepted with no voucher provider installed');
        $this->assertSame(0, Bet::query()->count(), 'WEAKNESS CONFIRMED: a refused free bet still created a bet row');
        $this->assertSame('1000.00', bcadd((string) $player['wallet']->fresh()->balance, '0', 2), 'WEAKNESS CONFIRMED: the wallet moved on a refused free bet');
    }

    /**
     * P7 - DESIGN WEAKNESS (expected RED while the lane is disabled by default). Target: BetPurchaseService /
     * BetPurchaseTransactionService, which debit the wallet unconditionally after the voucher has been spent.
     * Probe: install a provider (the lane's own fake: it validates and consumes a voucher worth the stake and, like any thin
     * adapter over FreeBetVoucherService::consume(), moves no money), place a voucher-funded bet through the production
     * placement service and read the wallet.
     * Safe property: a bet paid for with a free-bet voucher must not ALSO debit the player's cash wallet.
     * Why it matters: this is the reason the lane must stay disabled (provider = null) until the purchase path is redesigned.
     */
    public function test_poc_p7_a_voucher_funded_bet_does_not_also_debit_the_cash_wallet(): void
    {
        $lane = $this->openLane('lane_game');
        $player = $this->player('1000.00');
        $this->limitFor($lane['draw'], '3d_direct', '123');

        config()->set('lottery_games.funding.free_bet_provider', FakeFreeBetVoucherProvider::class);
        $provider = new FakeFreeBetVoucherProvider;
        $provider->value = '10.00';
        $this->app->instance(FakeFreeBetVoucherProvider::class, $provider);

        $receipt = app(GameBetPlacementService::class)->place(
            userId: (int) $player['user']->getKey(),
            selection: new DigitBetSelection('lane_game', '3d_direct', '123', '10.00'),
            drawId: (int) $lane['draw']->getKey(),
            idempotencyKey: $this->key('poc-p7'),
            voucherId: self::VOUCHER,
            fundingSource: 'free_bet',
        );

        $this->assertSame('accepted', $receipt['status']);
        $this->assertSame(1, $provider->consumeCount(), 'the voucher was spent once');

        $balance = bcadd((string) $player['wallet']->fresh()->balance, '0', 2);
        $this->assertSame(
            '1000.00',
            $balance,
            'WEAKNESS CONFIRMED (design): the voucher was consumed ('.$provider->consumeCount().'x) AND the cash wallet was debited '
            .bcsub('1000.00', $balance, 2).' - the player pays the stake and loses the voucher.'
        );
    }
}
