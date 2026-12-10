<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\DTOs\Payment\GatewayWithdrawalResponse;
use App\DTOs\Payment\WithdrawalReconciliationFacts;
use App\Enums\AuditAction;
use App\Enums\PaymentStatus;
use App\Enums\RiskLevel;
use App\Enums\ThaiBankPayoutState;
use App\Enums\WithdrawalStatus;
use App\Exceptions\FinancialException;
use App\Exceptions\WithdrawalReconciliationException;
use App\Jobs\PollThaiBankPayoutStatusJob;
use App\Models\AuditLog;
use App\Models\MemberBankAccount;
use App\Models\Payment;
use App\Models\ThaiBankPayoutAttempt;
use App\Models\User;
use App\Models\Wallet;
use App\Models\Withdrawal;
use App\Models\WithdrawalReconciliation;
use App\Services\Finance\Money;
use App\Services\Finance\WalletHoldService;
use App\Services\Finance\WithdrawalApprovalService;
use App\Services\Finance\WithdrawalCompletionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Evidence-backed reconciliation. Bank attempts are queried, never dispatched again. */
final class WithdrawalReconciliationService
{
    public function __construct(
        private readonly WithdrawalReconciliationAccess $access,
        private readonly WithdrawalReconciliationEvidenceStore $evidence,
        private readonly WithdrawalDisbursementService $dispatch,
        private readonly WalletHoldService $holds,
        private readonly WithdrawalCompletionService $completion,
        private readonly WithdrawalApprovalService $approval,
    ) {}

    /** Historical rows without a routing key retain their original method. */
    public function resolveGatewayKey(Withdrawal $withdrawal): string
    {
        return array_key_exists('gateway_key', $withdrawal->metadata ?? [])
            ? $this->dispatch->resolveGatewayKey($withdrawal)
            : $withdrawal->method->value;
    }

    /**
     * Obtain bank evidence through the same locked, non-resending poller used by the queue.
     * Operator rails retain their evidence-backed maker/checker workflow.
     */
    public function reconcile(Withdrawal $withdrawal): GatewayWithdrawalResponse
    {
        if (DB::transactionLevel() > 0 || DB::connection()->getPdo()->inTransaction()) {
            throw FinancialException::withCode('reconciliation_requires_top_level', 'Bank status reconciliation must run outside a SQL transaction.');
        }
        $row = Withdrawal::query()->findOrFail($withdrawal->getKey());
        $key = $this->resolveGatewayKey($row);
        app(PaymentGatewayManager::class)->driver($key);
        if ($key !== 'thai_bank') {
            return GatewayWithdrawalResponse::pending($row->provider_reference, metadata: [
                'gateway_key' => $key,
                'state' => 'reconciliation_required',
                'reconciliation_required' => true,
            ]);
        }

        $attempt = ThaiBankPayoutAttempt::query()->where('withdrawal_id', $row->getKey())
            ->where('withdrawal_reference', $row->reference_number)->first();
        if (! $attempt instanceof ThaiBankPayoutAttempt) {
            $log = new AuditLog;
            $log->fill(['action' => AuditAction::Reconcile, 'risk_level' => RiskLevel::High,
                'auditable_type' => Withdrawal::class, 'auditable_id' => $row->getKey(),
                'description' => 'Routed Thai bank withdrawal has no matching payout attempt; hold preserved without resending.',
                'metadata' => ['withdrawal_id' => (int) $row->getKey(), 'reason_code' => 'thai_payout_attempt_missing']]);
            $log->save();

            return GatewayWithdrawalResponse::uncertain(metadata: ['gateway_key' => $key, 'reason' => 'thai_payout_attempt_missing']);
        }

        app()->call([new PollThaiBankPayoutStatusJob((int) $attempt->getKey()), 'handle']);
        $row->refresh();
        $attempt->refresh();
        if ($row->status === WithdrawalStatus::Completed && $attempt->state === ThaiBankPayoutState::Settled
            && is_string($attempt->provider_reference) && $attempt->provider_reference !== '') {
            return GatewayWithdrawalResponse::completed($attempt->provider_reference);
        }
        if ($row->status === WithdrawalStatus::Failed && $attempt->state === ThaiBankPayoutState::Rejected) {
            return GatewayWithdrawalResponse::failed('The bank confirmed the payout was rejected.');
        }

        return $attempt->state === ThaiBankPayoutState::Accepted
            ? GatewayWithdrawalResponse::pending($attempt->provider_reference, metadata: ['gateway_key' => $key, 'reconciliation_required' => true])
            : GatewayWithdrawalResponse::uncertain($attempt->provider_reference, metadata: ['gateway_key' => $key]);
    }

    public function request(User $actor, int $withdrawalId, WithdrawalReconciliationFacts $facts, UploadedFile $file): WithdrawalReconciliation
    {
        $this->access->authorize($actor, WithdrawalReconciliationAccess::REQUEST);
        // Storage cannot participate in SQL rollback. An unreferenced encrypted blob
        // may remain after refusal; never delete a blob another committed case uses.
        $artifact = $this->evidence->store($file);

        return DB::transaction(function () use ($actor, $withdrawalId, $facts, $artifact): WithdrawalReconciliation {
            $maker = $this->access->authorize($actor, WithdrawalReconciliationAccess::REQUEST);
            [$row, $wallet, $payment] = $this->locked($withdrawalId);
            $this->assertNotBeneficiary($row, $maker);
            $this->assertOpen($row, $wallet, $payment, $facts);
            $snapshot = $this->snapshot($row, $payment);
            $key = hash('sha256', json_encode([$snapshot, $facts->values, $artifact], JSON_THROW_ON_ERROR));
            $existing = WithdrawalReconciliation::query()->where('request_key', $key)->first();
            if ($existing) {
                return $existing;
            }
            $case = new WithdrawalReconciliation;
            $case->forceFill(['withdrawal_id' => $row->id, 'payment_id' => $payment->id, 'maker_id' => $maker->id,
                'request_key' => $key, 'snapshot_hash' => $snapshot, 'facts' => $facts->values,
                'evidence_sha256' => $artifact['sha256'], 'evidence_bytes' => $artifact['bytes'], 'status' => 'pending'])->save();
            $this->audit($case, $maker, 'Provider evidence submitted for independent reconciliation review.');

            return $case;
        }, 3);
    }

    /** Sensitive, pending-case-only target inspection for the independent checker. No financial mutation. */
    public function destinationForReview(User $actor, WithdrawalReconciliation $candidate): array
    {
        $this->access->authorize($actor, WithdrawalReconciliationAccess::REVIEW);

        return DB::transaction(function () use ($actor, $candidate): array {
            $checker = $this->access->authorize($actor, WithdrawalReconciliationAccess::REVIEW);
            $route = WithdrawalReconciliation::query()->findOrFail($candidate->getKey());
            [$row, $wallet, $payment] = $this->locked((int) $route->withdrawal_id);
            $case = WithdrawalReconciliation::query()->lockForUpdate()->findOrFail($route->id);
            $this->assertNotBeneficiary($row, $checker);
            if ((int) $checker->id === (int) $case->maker_id || $case->status !== 'pending') {
                throw new WithdrawalReconciliationException('independent_pending_review_required');
            }
            $this->assertOpen($row, $wallet, $payment, WithdrawalReconciliationFacts::fromArray($case->facts));
            if (! hash_equals($case->snapshot_hash, $this->snapshot($row, $payment))) {
                throw new WithdrawalReconciliationException('evidence_snapshot_changed');
            }
            $details = $this->destinationDetails($row);
            $this->audit($case, $checker, 'Independent checker inspected the original private payout destination.');

            return ['withdrawal_id' => (int) $row->id, 'payout_details' => $details];
        }, 3);
    }

    public function decide(User $actor, WithdrawalReconciliation $candidate, string $decision, string $note, bool $evidenceVerified): WithdrawalReconciliation
    {
        $this->access->authorize($actor, WithdrawalReconciliationAccess::REVIEW);
        if (! in_array($decision, ['apply', 'reject'], true) || mb_strlen(trim($note)) < 15 || mb_strlen($note) > 1000
            || ($decision === 'apply' && ! $evidenceVerified)) {
            throw new WithdrawalReconciliationException('independent_evidence_verification_required');
        }

        return DB::transaction(function () use ($actor, $candidate, $decision, $note): WithdrawalReconciliation {
            $checker = $this->access->authorize($actor, WithdrawalReconciliationAccess::REVIEW);
            // Re-read routing identity; never trust caller-mutated model attributes.
            $route = WithdrawalReconciliation::query()->findOrFail($candidate->getKey());
            [$row, $wallet, $payment] = $this->locked((int) $route->withdrawal_id);
            $case = WithdrawalReconciliation::query()->lockForUpdate()->findOrFail($route->id);
            $this->assertNotBeneficiary($row, $checker);
            if ((int) $case->maker_id === (int) $checker->id) {
                throw new WithdrawalReconciliationException('maker_cannot_check');
            }
            if ($case->status !== 'pending') {
                if ((int) $case->checker_id === (int) $checker->id && $case->status === ($decision === 'apply' ? 'applied' : 'rejected')) {
                    return $case; // No financial mutation or rewritten decision audit on replay.
                }
                throw new WithdrawalReconciliationException('decision_already_final');
            }
            if ($decision === 'apply') {
                $maker = User::query()->find($case->maker_id);
                if (! $maker) {
                    throw new WithdrawalReconciliationException('maker_authority_no_longer_valid');
                }
                $this->access->authorize($maker, WithdrawalReconciliationAccess::REQUEST);
                $this->assertNotBeneficiary($row, $maker);
                $facts = WithdrawalReconciliationFacts::fromArray($case->facts);
                $this->assertOpen($row, $wallet, $payment, $facts);
                if ((int) $case->payment_id !== (int) $payment->id || ! hash_equals($case->snapshot_hash, $this->snapshot($row, $payment))) {
                    throw new WithdrawalReconciliationException('evidence_snapshot_changed');
                }
                // Re-decrypt and hash the actual artifact at the irreversible boundary.
                $this->evidence->read($case->evidence_sha256, (int) $case->evidence_bytes);
                $this->bindProviderReference($row, $payment, $case, $facts);
                $providerReference = $facts->values['provider_reference'];
                $payment->gateway_reference = $providerReference;
                $row->provider_reference = $providerReference;
                $row->provider = $facts->values['provider'];
                $row->save();
                if ($facts->completed()) {
                    $payment->status = PaymentStatus::Captured;
                    $payment->captured_at = now();
                    $payment->save();
                    $this->completion->complete($row, null, ['provider' => $row->provider, 'provider_reference' => $providerReference,
                        'metadata' => ['withdrawal_reconciliation_id' => (int) $case->id]]);
                } else {
                    $payment->status = PaymentStatus::Failed;
                    $payment->failed_at = now();
                    $payment->failure_reason = 'Independent provider-evidence review confirmed definitive non-acceptance.';
                    $payment->save();
                    $this->approval->markFailed($row, $payment->failure_reason, verifiedFinalFailure: true);
                }
                $row->refresh();
                $metadata = $row->metadata;
                $metadata[WithdrawalDisbursementService::CLAIM]['state'] = $facts->completed() ? 'completed' : 'failed';
                $metadata[WithdrawalDisbursementService::CLAIM]['provider_reference'] = $providerReference;
                $metadata['outbound_reconciliation_id'] = (int) $case->id;
                $row->metadata = $metadata;
                $row->save();
            }
            $case->forceFill(['status' => $decision === 'apply' ? 'applied' : 'rejected', 'checker_id' => $checker->id,
                'decision_note' => trim($note), 'decided_at' => now()])->save();
            $this->audit($case, $checker, $decision === 'apply'
                ? 'Independent provider evidence applied through canonical withdrawal finance services.'
                : 'Provider evidence case rejected; withdrawal and reservation unchanged.');

            return $case;
        }, 3);
    }

    private function locked(int $id): array
    {
        $route = Withdrawal::query()->findOrFail($id);
        $wallet = Wallet::query()->lockForUpdate()->findOrFail($route->wallet_id);
        $row = Withdrawal::query()->lockForUpdate()->findOrFail($id);
        $payments = Payment::query()->where('payable_type', Withdrawal::class)->where('payable_id', $row->id)->lockForUpdate()->limit(2)->get();
        if ($payments->count() !== 1) {
            throw new WithdrawalReconciliationException('one_bound_payment_required');
        }

        return [$row, $wallet, $payments->sole()];
    }

    private function assertOpen(Withdrawal $row, Wallet $wallet, Payment $payment, WithdrawalReconciliationFacts $facts): void
    {
        if ($this->resolveGatewayKey($row) === 'thai_bank') {
            throw new WithdrawalReconciliationException('thai_bank_status_reconciliation_required');
        }
        $claim = $this->dispatch->inspectReconciliationClaim($row, $wallet, $payment);
        $this->destinationDetails($row);
        $v = $facts->values;
        if ($row->status !== WithdrawalStatus::Processing || $row->financial_transaction_id !== null || $payment->status !== PaymentStatus::Pending
            || ! in_array($claim['state'], ['sending', 'unknown', 'pending', 'legacy_unknown', 'reconciliation_required'], true)
            || $v['internal_reference'] !== $row->reference_number || $v['provider'] !== $this->gateway($row->method->value)
            || $v['currency'] !== $row->currency->value || $v['gross_amount'] !== (string) $row->amount
            || $v['net_amount'] !== (string) $row->net_amount
            || ($row->provider_reference && $row->provider_reference !== $v['provider_reference'])
            || ($payment->gateway_reference && $payment->gateway_reference !== $v['provider_reference'])
            || ! $this->holds->hasHoldOfAtLeast($wallet, Money::of((string) $row->amount, $row->currency))) {
            throw new WithdrawalReconciliationException('evidence_obligation_conflict');
        }
        try {
            if (! is_string($claim['started_at'] ?? null) || CarbonImmutable::parse($v['observed_at'])->isBefore(CarbonImmutable::parse($claim['started_at']))) {
                throw new \RuntimeException;
            }
        } catch (\Throwable) {
            throw new WithdrawalReconciliationException('evidence_predates_dispatch_claim');
        }
    }

    private function destinationDetails(Withdrawal $row): array
    {
        $allowed = ['destination_type', 'bank_name', 'bank_code', 'branch', 'branch_code', 'account_name', 'account_number',
            'beneficiary_name', 'beneficiary_address', 'bank_address', 'iban', 'swift', 'bic', 'routing_number',
            'phone', 'mobile', 'wallet_number', 'address', 'crypto_address', 'network', 'country', 'currency',
            'stripe_account_id', 'recipient_id', 'sort_code', 'account_type', 'method'];
        $identifiers = match ($this->gateway($row->method->value)) {
            'bank_transfer' => ['account_number', 'iban'],
            'bkash', 'nagad' => ['phone', 'mobile', 'wallet_number', 'account_number'],
            'crypto' => ['address', 'crypto_address', 'account_number'],
            'stripe' => ['stripe_account_id', 'recipient_id'],
            default => [],
        };
        $details = $row->payout_details;
        if (! is_array($details) || $details === [] || array_diff(array_keys($details), $allowed)
            || array_any($details, fn ($value) => ! is_string($value) || trim($value) === '' || strlen($value) > 500)
            || ! array_any($identifiers, fn ($key) => isset($details[$key]))
            || (isset($details['destination_type'])
                && ($row->method->value !== 'bank_transfer' || $details['destination_type'] !== 'bank_account'))
            || (isset($details['method']) && $this->gateway($details['method']) !== $this->gateway($row->method->value))) {
            // A withdrawal requested against a SAVED, verified bank account (member_bank_account_id)
            // stores only a non-secret snapshot in payout_details - bank_code, account_name and
            // account_last4 - or nothing at all (the API sends []). That snapshot has no account
            // number, so the check above refused every such withdrawal here, and the independent
            // checker could neither inspect the destination nor apply EITHER outcome. The real
            // destination is the saved account the row points at, so resolve it from there. The
            // refusal below still applies to every shape that is not exactly that.
            $saved = $this->savedAccountDestination($row, $details);
            if ($saved !== null) {
                return $saved;
            }

            throw new WithdrawalReconciliationException('payout_schema_requires_private_adapter_review');
        }

        return $details;
    }

    /**
     * Destination of a withdrawal that was requested against a saved bank account.
     *
     * Read-only: nothing is written and payout_details (which the terms fingerprint covers) is never
     * altered. Returns null - and the caller keeps refusing - unless ALL of these hold:
     *   - the withdrawal is a bank-transfer-rail row that links member_bank_account_id,
     *   - payout_details is empty or exactly the snapshot shape this codebase writes
     *     (bank_code / account_name / account_last4) and every value present agrees with the account,
     *   - the saved account exists (not removed) and belongs to the withdrawal's own user.
     *
     * @param  mixed  $details  the raw payout_details attribute
     * @return array<string, string>|null
     */
    private function savedAccountDestination(Withdrawal $row, mixed $details): ?array
    {
        if ($this->gateway($row->method->value) !== 'bank_transfer') {
            return null;
        }
        $accountId = $row->member_bank_account_id;
        if (! is_int($accountId) && ! (is_string($accountId) && ctype_digit($accountId))) {
            return null;
        }
        if ($details === null) {
            $details = [];
        }
        if (! is_array($details) || array_diff(array_keys($details), ['bank_code', 'account_name', 'account_last4']) !== []) {
            return null;
        }

        $account = MemberBankAccount::query()->find((int) $accountId);
        if (! $account instanceof MemberBankAccount || (int) $account->member_id !== (int) $row->user_id) {
            return null;
        }

        $bankCode = trim((string) $account->bank_code);
        $accountName = trim((string) $account->account_name);
        $accountNumber = trim((string) $account->account_number);
        if ($bankCode === '' || $accountName === '' || $accountNumber === '' || strlen($accountNumber) > 500) {
            return null;
        }
        // Every snapshot value that is present must be exactly what the saved account holds.
        foreach (['bank_code' => $bankCode, 'account_name' => $accountName, 'account_last4' => (string) $account->last4] as $key => $expected) {
            if (array_key_exists($key, $details) && (! is_string($details[$key]) || ! hash_equals($expected, $details[$key]))) {
                return null;
            }
        }

        return [
            'destination_type' => 'bank_account',
            'bank_code' => $bankCode,
            'account_name' => $accountName,
            'account_number' => $accountNumber,
        ];
    }

    /** Unique SQL binding serializes reuse across different wallets within this lane. */
    private function bindProviderReference(Withdrawal $row, Payment $payment, WithdrawalReconciliation $case, WithdrawalReconciliationFacts $facts): void
    {
        $provider = $facts->values['provider'];
        $reference = $facts->values['provider_reference'];
        try {
            app(WithdrawalProviderReferenceService::class)->bind($row, $provider, $reference, $payment);
        } catch (FinancialException $exception) {
            if ($exception->errorCode() === 'withdrawal_provider_reference_conflict') {
                throw new WithdrawalReconciliationException('provider_reference_already_bound');
            }
            throw $exception;
        }
        // Preserve the Part28 legacy index for older reports/rollback compatibility.
        // New merchant-account scopes use only the shared scoped ownership table.
        if (app(WithdrawalProviderAccountService::class)->stored($row) === WithdrawalProviderAccountService::LEGACY) {
            DB::table('withdrawal_reconciliation_references')->insertOrIgnore([
                'provider_key' => hash('sha256', json_encode([$provider, $reference], JSON_THROW_ON_ERROR)),
                'withdrawal_id' => $row->id, 'payment_id' => $payment->id, 'reconciliation_id' => $case->id, 'created_at' => now(),
            ]);
        }
    }

    private function snapshot(Withdrawal $row, Payment $payment): string
    {
        return hash('sha256', json_encode([$row->id, $row->metadata[WithdrawalDisbursementService::CLAIM],
            $row->provider, $row->provider_reference, $this->resolveGatewayKey($row), $payment->id, $payment->gateway_reference, $payment->metadata], JSON_THROW_ON_ERROR));
    }

    private function assertNotBeneficiary(Withdrawal $row, User $actor): void
    {
        if ((int) $row->user_id === (int) $actor->id) {
            throw new WithdrawalReconciliationException('beneficiary_cannot_reconcile_own_withdrawal');
        }
    }

    private function gateway(string $name): string
    {
        return $name === 'manual' ? 'bank_transfer' : $name;
    }

    private function audit(WithdrawalReconciliation $case, User $actor, string $description): void
    {
        $log = new AuditLog;
        $log->fill(['user_id' => $actor->id, 'action' => AuditAction::Withdraw, 'risk_level' => RiskLevel::Critical,
            'auditable_type' => WithdrawalReconciliation::class, 'auditable_id' => $case->id, 'description' => $description,
            'metadata' => ['withdrawal_id' => (int) $case->withdrawal_id, 'reconciliation_id' => (int) $case->id,
                'case_status' => $case->status, 'evidence_sha256' => $case->evidence_sha256]]);
        $log->save();
    }
}
