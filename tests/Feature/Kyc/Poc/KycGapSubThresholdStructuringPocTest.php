<?php

declare(strict_types=1);

namespace Tests\Feature\Kyc\Poc;

use App\Enums\Currency;
use App\Enums\KycDocumentType;
use App\Enums\WithdrawalStatus;
use App\Exceptions\FinancialException;
use App\Models\KycDocument;
use App\Models\User;
use App\Services\Compliance\WithdrawalKycCumulativeGate;
use App\Services\Withdrawal\WithdrawalKycGateService as ApprovalLaneGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Kyc\Poc\Concerns\MakesWithdrawalRows;
use Tests\TestCase;

/**
 * GAP 2 (fixed): the KYC threshold is judged over the member's TOTAL withdrawals, not one request at a time.
 * Request lane: WithdrawalKycCumulativeGate::assertCanRequest(). Approval lane: Withdrawal\WithdrawalKycGateService::isMandatoryFor().
 */
final class KycGapSubThresholdStructuringPocTest extends TestCase
{
    use MakesWithdrawalRows;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'finance.withdrawal.kyc_gate_enabled' => true,
            'finance.withdrawal.kyc_gate_threshold' => '5000.00',
            'finance.withdrawal.kyc_gate_cumulative_enabled' => true,
            'finance.withdrawal.kyc_gate_window_days' => 30,
            'finance.withdrawal.kyc_gate_audit' => false,
        ]);
    }

    private function assertRefused(User $user, string $amount): void
    {
        try {
            app(WithdrawalKycCumulativeGate::class)->assertCanRequest($user, $amount, Currency::THB);
        } catch (FinancialException $e) {
            $this->assertSame('kyc_gate_withdrawal_denied', $e->errorCode());

            return;
        }

        $this->fail('GAP: the unverified member was allowed through.');
    }

    private function assertAllowed(User $user, string $amount): void
    {
        app(WithdrawalKycCumulativeGate::class)->assertCanRequest($user, $amount, Currency::THB);
        $this->addToAssertionCount(1);
    }

    public function test_the_second_small_request_that_reaches_the_threshold_in_total_is_refused(): void
    {
        $user = User::factory()->create();

        $this->assertAllowed($user, '4999.99');                    // alone: below the threshold
        $this->makeWithdrawal($user, '4999.99');

        $this->assertRefused($user, '1000.00');                     // 4999.99 + 1000.00 >= 5000.00
    }

    public function test_many_small_requests_cannot_add_up_past_the_threshold(): void
    {
        $user = User::factory()->create();
        $passed = '0.00';

        for ($i = 0; $i < 8; $i++) {
            try {
                app(WithdrawalKycCumulativeGate::class)->assertCanRequest($user, '1200.00', Currency::THB);
            } catch (FinancialException) {
                break;
            }

            $this->makeWithdrawal($user, '1200.00');
            $passed = bcadd($passed, '1200.00', 2);
        }

        $this->assertSame('4800.00', $passed, 'Four requests of 1200 fit under 5000 (total 4800); the fifth would make 6000 and must be refused.');
    }

    public function test_rejected_failed_and_cancelled_requests_do_not_count(): void
    {
        $user = User::factory()->create();
        $this->makeWithdrawal($user, '4000.00', WithdrawalStatus::Rejected);
        $this->makeWithdrawal($user, '4000.00', WithdrawalStatus::Failed);
        $this->makeWithdrawal($user, '4000.00', WithdrawalStatus::Cancelled);

        $this->assertAllowed($user, '4000.00');
    }

    public function test_requests_outside_the_window_do_not_count_but_the_whole_history_window_counts_them(): void
    {
        $user = User::factory()->create();
        $this->makeWithdrawal($user, '4500.00', WithdrawalStatus::Completed, now()->subDays(40));

        $this->assertAllowed($user, '1000.00');                     // window 30 days: the 40-day-old request is out

        config(['finance.withdrawal.kyc_gate_window_days' => 0]);   // whole history
        $this->assertRefused($user, '1000.00');
    }

    public function test_a_verified_member_is_not_limited_by_the_cumulative_rule(): void
    {
        $user = User::factory()->create();
        KycDocument::factory()->verified()->create(['user_id' => $user->id, 'document_type' => KycDocumentType::NationalId]);
        $this->makeWithdrawal($user, '4999.99');

        $this->assertAllowed($user, '1000.00');
    }

    public function test_switching_the_cumulative_rule_off_restores_the_old_behaviour(): void
    {
        config(['finance.withdrawal.kyc_gate_cumulative_enabled' => false]);

        $user = User::factory()->create();
        $this->makeWithdrawal($user, '4999.99');

        $this->assertAllowed($user, '1000.00');
    }

    public function test_approval_lane_holds_the_request_that_crosses_the_threshold_in_total(): void
    {
        $user = User::factory()->create();
        $first = $this->makeWithdrawal($user, '3000.00');
        $second = $this->makeWithdrawal($user, '3000.00');          // 3000 + 3000 >= 5000
        $gate = app(ApprovalLaneGate::class);

        $this->assertFalse($gate->isMandatoryFor($first), 'The first request is alone below the threshold.');
        $this->assertTrue($gate->isMandatoryFor($second), 'GAP: the request that completes the total must need KYC at approval too.');
    }

    public function test_control_a_single_request_at_the_threshold_is_still_refused_by_the_per_request_gate(): void
    {
        $this->expectException(FinancialException::class);

        app(\App\Services\Compliance\WithdrawalKycGateService::class)->assertCanWithdraw(User::factory()->create(), '5000.00', Currency::THB);
    }
}
