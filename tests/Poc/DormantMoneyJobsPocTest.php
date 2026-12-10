<?php

declare(strict_types=1);

namespace Tests\Poc;

use App\Enums\PayoutStatus;
use App\Jobs\DisburseApprovedPrizeJob;
use App\Models\PrizeDisbursement;
use App\Services\Finance\ApprovedWalletPayoutService;
use App\Services\Prize\PrizeDisbursementService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Payment\PaymentTestCase;
use Tests\Support\CreatesPlayerPrizeClaim;

/**
 * PoC tests for money-moving jobs that nothing dispatches today (QueueDispatchContractTest::DEFERRED).
 *
 * Their exposure is "only if someone dispatches them" (an operator pushing a payload, a producer added later). The PoCs ask
 * whether the job protects itself or whether the protection lives only in a producer that does not exist.
 * Each test asserts the SAFE property; a failure message starts with "WEAKNESS CONFIRMED:".
 */
final class DormantMoneyJobsPocTest extends PaymentTestCase
{
    use CreatesPlayerPrizeClaim;

    /**
     * P9a - target: DisburseApprovedPrizeJob::handle -> PrizeDisbursementService::reserve/disburse. The deferral note says the
     * job is "gated behind PRIZE_PAYOUT_SAFETY_MODE=LIVE, which is DISABLED by default". Probe: an approved, intake-complete
     * claim, the shipped DISABLED mode, run the job's handle().
     * Safe property: with the payout switch DISABLED the job must not mark the payout Completed / disbursed, because no money
     * moved; the canonical payment lane (ApprovedWalletPayoutService) is the only thing allowed to complete it.
     */
    #[Test]
    public function poc_p9a_disburse_job_does_not_complete_a_payout_while_the_payout_switch_is_disabled(): void
    {
        $this->assertSame('DISABLED', config('finance.prize_payout.safety_mode'), 'this PoC is about the shipped default');

        $f = $this->playerClaimFixture();
        $this->submitPlayerClaim($f);
        $this->approvePlayerClaim($f);
        $this->intakePlayerClaim($f);

        $walletBefore = $f['owner']['wallet']->fresh()->balance;

        $out = (new DisburseApprovedPrizeJob($f['row']->id))->handle(app(PrizeDisbursementService::class));

        $row = $f['row']->fresh();
        $walletAfter = $f['owner']['wallet']->fresh()->balance;
        $disbursed = PrizeDisbursement::query()->where('status', 'disbursed')->count();

        // Measured on the shipped code: the job REFUSES ("managed_payout_route_required": a payout that went through the managed
        // financial intake belongs to ApprovedWalletPayoutService, not to this legacy path). Asserting the refusal keeps the PoC
        // from passing vacuously if the claim fixture ever stops reaching that state.
        $this->assertNotNull($out['skipped'], 'WEAKNESS CONFIRMED: the job did not refuse a managed payout: '.json_encode($out));
        $this->assertSame($walletBefore, $walletAfter, 'the wallet must not move in this PoC (it does not credit); result: '.json_encode($out));
        $this->assertNotSame(
            PayoutStatus::Completed,
            $row->status,
            'WEAKNESS CONFIRMED: with PRIZE_PAYOUT_SAFETY_MODE=DISABLED the job marked the payout Completed ('.$disbursed.' disbursed row(s)) '
            .'while the wallet balance stayed '.$walletAfter.'. job result: '.json_encode($out)
        );
    }

    /**
     * P9c - same probe in the state BEFORE financial intake (claim approved, payout still unmanaged). Measured: the eligibility
     * lane refuses (PRIZE_DISB_INELIGIBLE), so the two guards (unmanaged-only reserve, eligibility) leave no state in which the
     * legacy job completes a payout that came through the current claim flow.
     */
    #[Test]
    public function poc_p9c_disburse_job_does_not_complete_an_approved_claim_that_has_not_entered_financial_intake(): void
    {
        $f = $this->playerClaimFixture();
        $this->submitPlayerClaim($f);
        $this->approvePlayerClaim($f);

        $walletBefore = $f['owner']['wallet']->fresh()->balance;
        $out = (new DisburseApprovedPrizeJob($f['row']->id))->handle(app(PrizeDisbursementService::class));

        $this->assertNotNull($out['skipped'], 'WEAKNESS CONFIRMED: the job did not refuse: '.json_encode($out));
        $this->assertNotSame(PayoutStatus::Completed, $f['row']->fresh()->status, 'WEAKNESS CONFIRMED: payout Completed with no payment: '.json_encode($out));
        $this->assertSame($walletBefore, $f['owner']['wallet']->fresh()->balance);
        $this->assertSame(0, PrizeDisbursement::query()->count(), 'WEAKNESS CONFIRMED: a disbursement row was created');
    }

    /**
     * P9b - consequence check for P9a: if the payout was completed without payment, can the REAL payment lane still pay it?
     * Safe property: after the job ran, ApprovedWalletPayoutService::execute() must still be able to pay the player (or the
     * job must not have completed the payout). A player whose payout is Completed but unpaid, and whom the real lane then
     * treats as already paid, is the money-correctness failure behind P9a.
     */
    #[Test]
    public function poc_p9b_the_real_payment_lane_can_still_pay_after_the_disburse_job_ran(): void
    {
        $f = $this->playerClaimFixture();
        $this->submitPlayerClaim($f);
        $this->approvePlayerClaim($f);
        $this->intakePlayerClaim($f);

        (new DisburseApprovedPrizeJob($f['row']->id))->handle(app(PrizeDisbursementService::class));

        $balanceBefore = $f['owner']['wallet']->fresh()->balance;

        try {
            $result = app(ApprovedWalletPayoutService::class)->execute($f['row']->id);
        } catch (\Throwable $e) {
            $this->fail('WEAKNESS CONFIRMED: after DisburseApprovedPrizeJob ran, the real payment lane refused to pay: '.$e::class.': '.$e->getMessage());
        }

        $balanceAfter = $f['owner']['wallet']->fresh()->balance;
        $this->assertSame('paid', $result['result'] ?? null, 'WEAKNESS CONFIRMED: the real payment lane answered '.json_encode($result).' instead of paying');
        $this->assertNotSame($balanceBefore, $balanceAfter, 'WEAKNESS CONFIRMED: payment lane said paid but the wallet did not change');
    }
}
