<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use App\Enums\Currency;
use App\Enums\WalletType;
use App\Exceptions\FinancialException;
use App\Models\Wallet;
use App\Services\Agent\AgentCommissionSettlementService;
use App\Services\Finance\WalletService;
use Tests\Feature\Agent\Concerns\BuildsCommissionCancellation;
use Tests\Feature\Finance\FinancialMasterTestCase;

/**
 * Production routing of an owned commission payout: the writer credits the wallet type named by
 * agent.settlement.target_wallet_type (default `commission`), never the agent's primary (cash) wallet, and refuses
 * instead of guessing when that wallet is missing or the type cannot be withdrawn from. tests/TestCase.php pins
 * `primary` for the older writer tests; this class restores the production default and mirrors
 * OwnedCommissionPayoutTest's fixture.
 */
final class CommissionWalletRoutingTest extends FinancialMasterTestCase
{
    use BuildsCommissionCancellation;

    protected function setUp(): void
    {
        parent::setUp();

        config(['agent.settlement.target_wallet_type' => WalletType::Commission->value]);
    }

    public function test_a_draw_payout_credits_the_commission_wallets_and_leaves_the_primary_wallets_alone(): void
    {
        $f = $this->commissionFixture();
        $wallets = app(WalletService::class);
        $agentCommission = $wallets->getOrCreateWallet($f['agent']->user_id, Currency::THB, WalletType::Commission);
        $parentCommission = $wallets->getOrCreateWallet($f['parent']->user_id, Currency::THB, WalletType::Commission);

        $result = app(AgentCommissionSettlementService::class)->settleForDraw($f['draw']->id);

        $this->assertSame(2, $result->commissionsSettled);
        $this->assertSame('0.60', $result->totalCommissionPaid);
        $this->assertSame('0.50', $agentCommission->fresh()->balance);
        $this->assertSame('0.10', $parentCommission->fresh()->balance);
        $this->assertSame('0.00', $f['agentWallet']->fresh()->balance);
        $this->assertSame('0.00', Wallet::query()
            ->where('user_id', $f['parent']->user_id)
            ->where('type', WalletType::Primary->value)
            ->sole()->balance);
    }

    public function test_a_payout_is_refused_and_nothing_moves_when_the_agent_has_no_commission_wallet(): void
    {
        $f = $this->commissionFixture();

        try {
            app(AgentCommissionSettlementService::class)->settleForDraw($f['draw']->id);
            $this->fail('The payout must be refused: the agent has a primary wallet but no commission wallet.');
        } catch (FinancialException) {
            // Refused, as intended.
        }

        $this->assertSame('0.00', $f['agentWallet']->fresh()->balance);
        $this->assertDatabaseCount('agent_commission_payouts', 0);
    }

    public function test_an_unknown_or_non_withdrawable_target_type_refuses_the_payout(): void
    {
        $f = $this->commissionFixture();

        foreach (['bogus', WalletType::Win->value, WalletType::Bonus->value] as $type) {
            config(['agent.settlement.target_wallet_type' => $type]);

            try {
                app(AgentCommissionSettlementService::class)->settleForDraw($f['draw']->id);
                $this->fail("Target type '{$type}' must refuse the payout.");
            } catch (FinancialException) {
                // Refused, as intended.
            }
        }

        $this->assertSame('0.00', $f['agentWallet']->fresh()->balance);
        $this->assertDatabaseCount('agent_commission_payouts', 0);
    }
}
