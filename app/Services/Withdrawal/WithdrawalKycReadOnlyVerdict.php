<?php

declare(strict_types=1);

namespace App\Services\Withdrawal;

use App\Enums\WithdrawalStatus;
use App\Models\Withdrawal;

/**
 * The cliff-edge KYC question answered WITHOUT writing anything.
 *
 * WithdrawalKycGateService::gate() owns its own transaction and refuses to run inside another one (it must be able to commit a
 * detention). WithdrawalDisbursementService::disburse() calls WithdrawalApprovalService::markProcessing() INSIDE its phase-1
 * transaction, and markProcessing() asks recheck(); recheck() turned the gate's "I cannot run inside a transaction" refusal
 * into "detained". So every approved withdrawal at or above the threshold was refused at the payout step, verified member or not.
 *
 * Inside a transaction recheck() now asks this class instead: same decision (is it mandatory? is the standing verified?), no write.
 * The recorded detention (verdict + audit line) is written by the top-level check that disburse() now makes before its
 * transaction opens.
 */
class WithdrawalKycReadOnlyVerdict
{
    /** @return array{verdict: string, anchor: string|null, detention: bool} */
    public function evaluate(Withdrawal $withdrawal): array
    {
        $gate = app(WithdrawalKycGateService::class);

        if (! in_array($withdrawal->status, [WithdrawalStatus::Pending, WithdrawalStatus::UnderReview, WithdrawalStatus::KycRequired, WithdrawalStatus::Approved], true)) {
            return ['verdict' => 'detained', 'anchor' => null, 'detention' => true]; // the gate itself forbids any other state
        }

        if (! $gate->isMandatoryFor($withdrawal)) {
            return ['verdict' => 'below_threshold', 'anchor' => null, 'detention' => false];
        }

        if ($gate->kycStandingFor((int) $withdrawal->user_id)['state'] === 'verified') {
            return ['verdict' => 'passed', 'anchor' => null, 'detention' => false];
        }

        return ['verdict' => 'detained', 'anchor' => null, 'detention' => true];
    }
}
