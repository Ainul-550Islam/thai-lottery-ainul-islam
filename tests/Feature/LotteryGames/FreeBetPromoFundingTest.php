<?php

declare(strict_types=1);

namespace Tests\Feature\LotteryGames;

use App\DTOs\Betting\BetCancellationData;
use App\DTOs\BetPurchaseData;
use App\DTOs\LotteryGames\DigitBetSelection;
use App\Enums\BetCancellationReason;
use App\Enums\BetStatus;
use App\Enums\LedgerEntryType;
use App\Exceptions\LotteryGameException;
use App\Models\Bet;
use App\Models\Draw;
use App\Models\FinancialTransaction;
use App\Models\GameBetAttribution;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Betting\BetCancellationService;
use App\Services\Betting\BetPurchaseService;
use App\Services\Betting\BetPurchaseWalletService;
use App\Services\LotteryGames\GameBetPlacementService;
use Tests\Support\LotteryGames\FakeFreeBetVoucherProvider;
use Tests\Support\LotteryGames\GameLaneTestCase;

/**
 * A free bet is paid for by the voucher - and ONLY by the voucher.
 *
 * THE WEAKNESS THIS PINS DOWN (tests/Poc P7)
 * The purchase engine used to debit the player's cash wallet for every bet, including one
 * whose stake a voucher had already paid. The player lost the voucher AND the cash.
 *
 * WHY THE DEBIT IS NOT SIMPLY SKIPPED
 * Every purchased bet is proven against exactly one original wallet debit: the ownership
 * claim, the sealed receipt and the replay proof hold a NOT NULL foreign key to it. So a
 * voucher-funded purchase keeps its debit and funds it differently: the voucher's worth is
 * credited into the locked wallet as a promotional credit in the same database
 * transaction, immediately before the ordinary debit consumes it.
 *
 *   promo credit   Dr 3000 adjustment-equity / Cr 2000 player liability
 *   stake debit    Dr 2000 player liability  / Cr 4000 bet revenue
 *
 * WHAT THIS FILE PROVES
 *   1. the player's cash does not move, and the ledger holds both movements, balanced;
 *   2. a player with no cash at all can place a free bet;
 *   3. CANCELLING A FREE BET RETURNS NOTHING IN CASH - the voucher cannot be turned into
 *      money - and the voucher itself comes back, once, under the key it was spent with;
 *   4. cancelling again changes nothing;
 *   5. an ordinary bet is untouched: no promotional row, the stake leaves the wallet;
 *   6. BetPurchaseService, which is the one that spends, refuses a voucher worth less than
 *      the stake on its own account.
 *
 * MONEY IS COMPARED AS DECIMAL STRINGS.
 */
final class FreeBetPromoFundingTest extends GameLaneTestCase
{
    private const VOUCHER = '987654';

    /**
     * @return array{game: \App\Models\LotteryGame, draw: Draw, user: User, wallet: Wallet}
     */
    private function ready(string $balance = '1000.00'): array
    {
        $lane = $this->openLane('lane_game');
        $player = $this->player($balance);

        $this->limitFor($lane['draw'], '3d_direct', '123');

        return [...$lane, ...$player];
    }

    private function installProvider(string $value = '10.00'): FakeFreeBetVoucherProvider
    {
        config()->set('lottery_games.funding.free_bet_provider', FakeFreeBetVoucherProvider::class);

        $provider = new FakeFreeBetVoucherProvider();
        $provider->value = $value;

        $this->app->instance(FakeFreeBetVoucherProvider::class, $provider);

        return $provider;
    }

    /**
     * @return array<string, mixed>
     */
    private function place(User $user, Draw $draw, string $seed, ?string $source = 'free_bet', ?string $voucher = self::VOUCHER): array
    {
        return app(GameBetPlacementService::class)->place(
            userId: (int) $user->getKey(),
            selection: new DigitBetSelection('lane_game', '3d_direct', '123', '10.00'),
            drawId: (int) $draw->getKey(),
            idempotencyKey: $this->key($seed),
            voucherId: $voucher,
            fundingSource: $source,
        );
    }

    private function balance(Wallet $wallet): string
    {
        return bcadd((string) $wallet->fresh()->balance, '0', 2);
    }

    /**
     * @return list<string> the persisted type of every transaction, oldest first
     */
    private function transactionTypes(): array
    {
        return FinancialTransaction::query()->orderBy('id')->get()
            ->map(static fn (FinancialTransaction $t): string => $t->type instanceof \BackedEnum ? (string) $t->type->value : (string) $t->type)
            ->all();
    }

    private function cancel(User $user, int $betId, string $seed): \App\DTOs\Betting\BetCancellationResult
    {
        return app(BetCancellationService::class)->cancel(new BetCancellationData(
            userId: (int) $user->getKey(),
            betIdentifier: (string) $betId,
            reason: BetCancellationReason::PlayerRequest,
            clientKey: $this->key($seed),
        ));
    }

    /**
     * @return array{debit: string, credit: string}
     */
    private function ledgerTotals(): array
    {
        $totals = ['debit' => '0', 'credit' => '0'];

        foreach (LedgerEntry::query()->get() as $entry) {
            $side = $entry->type === LedgerEntryType::Debit ? 'debit' : 'credit';
            $totals[$side] = bcadd($totals[$side], (string) $entry->amount, 2);
        }

        return $totals;
    }

    // =========================================================================
    // 1. Purchase: the voucher pays, the cash does not move, the ledger balances
    // =========================================================================

    public function test_a_voucher_funded_bet_leaves_the_cash_untouched_and_the_ledger_balanced(): void
    {
        ['draw' => $draw, 'user' => $user, 'wallet' => $wallet] = $this->ready();
        $provider = $this->installProvider();

        $receipt = $this->place($user, $draw, 'promo-happy');

        $this->assertSame('accepted', $receipt['status']);
        $this->assertSame('1000.00', $this->balance($wallet), 'the voucher paid; the player\'s cash did not move');
        $this->assertSame(1, $provider->consumeCount());

        // Both movements are on the ledger, in the order they happened.
        $this->assertSame(['adjustment', 'bet_placement'], $this->transactionTypes(), 'the promotional credit, then the stake debit');

        $totals = $this->ledgerTotals();
        $this->assertSame('20.00', $totals['debit'], 'two postings of 10.00, debit side');
        $this->assertSame($totals['debit'], $totals['credit'], 'every posting balances');

        // The promotional credit is booked against the adjustment-equity account (3000),
        // the account this project already uses for coupons and loyalty rewards.
        $promo = app(BetPurchaseWalletService::class)->promoCreditFor((int) $receipt['bet_id']);
        $this->assertInstanceOf(FinancialTransaction::class, $promo);
        $this->assertSame('10.00', bcadd((string) $promo->amount, '0', 2));

        $counterCodes = LedgerEntry::query()
            ->where('financial_transaction_id', $promo->getKey())
            ->where('type', LedgerEntryType::Debit->value)
            ->pluck('ledger_account_id')
            ->map(static fn ($id): string => (string) LedgerAccount::query()->whereKey($id)->value('code'))
            ->all();
        $this->assertSame(['3000'], $counterCodes, 'the promotion is paid out of adjustment-equity');

        $this->assertSame(BetStatus::Active, Bet::query()->findOrFail($receipt['bet_id'])->status);
    }

    public function test_a_player_with_no_cash_at_all_can_place_a_free_bet(): void
    {
        ['draw' => $draw, 'user' => $user, 'wallet' => $wallet] = $this->ready('0.00');
        $this->installProvider();

        $receipt = $this->place($user, $draw, 'promo-empty-wallet');

        $this->assertSame('accepted', $receipt['status']);
        $this->assertSame('0.00', $this->balance($wallet), 'nothing was ever the player\'s to spend, and nothing was');
    }

    // =========================================================================
    // 2. Cancellation: a voucher cannot be turned into cash
    // =========================================================================

    public function test_cancelling_a_free_bet_returns_no_cash_and_gives_the_voucher_back_once(): void
    {
        ['draw' => $draw, 'user' => $user, 'wallet' => $wallet] = $this->ready();
        $provider = $this->installProvider();

        $receipt = $this->place($user, $draw, 'promo-cancel');
        $this->assertSame('1000.00', $this->balance($wallet));

        $result = $this->cancel($user, (int) $receipt['bet_id'], 'promo-cancel-1');

        $this->assertFalse($result->replayed);
        $this->assertSame(BetStatus::Cancelled, Bet::query()->findOrFail($receipt['bet_id'])->status);

        // THE POINT: the player ends with exactly the cash they started with. Without the
        // clawback the refund would have left 1010.00 - a voucher converted into money.
        $this->assertSame('1000.00', $this->balance($wallet), 'cancelling a free bet pays no cash');

        $this->assertSame(
            ['adjustment', 'bet_placement', 'bet_refund', 'adjustment'],
            $this->transactionTypes(),
            'credit, debit, refund, and the clawback that cancels the credit',
        );

        $totals = $this->ledgerTotals();
        $this->assertSame($totals['debit'], $totals['credit'], 'the books still balance after the cancellation');

        // The voucher came back once, under the very key it was spent with.
        $this->assertSame(1, $provider->consumeCount());
        $this->assertSame(1, $provider->reverseCount(), 'the voucher is handed back');
        $this->assertSame(
            $provider->consumptions[0]['idempotency_key'],
            $provider->reversals[0]['idempotency_key'],
            'the reversal is keyed by the spend key, so the voucher lane can match them',
        );
        $this->assertSame(self::VOUCHER, $provider->reversals[0]['voucher_id']);
        $this->assertSame((int) $user->getKey(), $provider->reversals[0]['user_id']);
    }

    public function test_cancelling_a_free_bet_twice_changes_nothing_the_second_time(): void
    {
        ['draw' => $draw, 'user' => $user, 'wallet' => $wallet] = $this->ready();
        $provider = $this->installProvider();

        $receipt = $this->place($user, $draw, 'promo-cancel-twice');

        $this->cancel($user, (int) $receipt['bet_id'], 'promo-twice-1');
        $again = $this->cancel($user, (int) $receipt['bet_id'], 'promo-twice-1');

        $this->assertTrue($again->replayed, 'the second request is recognised as a replay');
        $this->assertSame('1000.00', $this->balance($wallet));
        $this->assertCount(4, FinancialTransaction::query()->get(), 'no second refund and no second clawback');
        $this->assertSame(1, $provider->reverseCount(), 'the voucher is not handed back twice');
    }

    // =========================================================================
    // 3. Ordinary bets are untouched
    // =========================================================================

    public function test_an_ordinary_bet_has_no_promotional_row_and_still_costs_its_stake(): void
    {
        ['draw' => $draw, 'user' => $user, 'wallet' => $wallet] = $this->ready();

        $receipt = $this->place($user, $draw, 'promo-real', null, null);

        $this->assertSame('real', $receipt['funding_source']);
        $this->assertSame('990.00', $this->balance($wallet), 'a real-money stake leaves the wallet');
        $this->assertSame(['bet_placement'], $this->transactionTypes(), 'one debit, no promotional credit');
        $this->assertNull(app(BetPurchaseWalletService::class)->promoCreditFor((int) $receipt['bet_id']));

        // And cancelling it refunds the stake in full, as it always did.
        $this->cancel($user, (int) $receipt['bet_id'], 'promo-real-cancel');
        $this->assertSame('1000.00', $this->balance($wallet));
        $this->assertSame(['bet_placement', 'bet_refund'], $this->transactionTypes());
    }

    // =========================================================================
    // 4. The service that spends the voucher checks it covers the stake
    // =========================================================================

    public function test_the_purchase_service_refuses_a_voucher_worth_less_than_the_stake(): void
    {
        ['draw' => $draw, 'user' => $user, 'wallet' => $wallet] = $this->ready();
        $provider = $this->installProvider('5.00');

        // Straight to BetPurchaseService, past the lane's own cover check: this service is
        // the one that spends the voucher and credits the stake, so it must not rely on a
        // caller having checked.
        $data = new BetPurchaseData(
            userId: (int) $user->getKey(),
            drawId: (int) $draw->getKey(),
            marketKey: '3d_direct',
            rawNumber: '123',
            rawStake: '10.00',
            idempotencyKey: $this->key('promo-short'),
            metadata: [],
            ignoredClientFields: [],
        );

        try {
            app(BetPurchaseService::class)->purchase($data, self::VOUCHER);
            $this->fail('a 5.00 voucher cannot pay for a 10.00 stake');
        } catch (LotteryGameException $e) {
            $this->assertSame('game_funding_unavailable', $e->errorCode());
            $this->assertSame('voucher_value_exceeded', $e->getMessage());
        }

        $this->assertSame(0, $provider->consumeCount(), 'the voucher was never spent');
        $this->assertSame(0, Bet::query()->count());
        $this->assertSame(0, GameBetAttribution::query()->count());
        $this->assertSame(0, FinancialTransaction::query()->count());
        $this->assertSame('1000.00', $this->balance($wallet));
    }
}
