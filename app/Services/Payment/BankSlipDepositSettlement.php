<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\FinancialException;
use App\Models\Deposit;
use App\Models\Payment;
use App\Services\Finance\DepositCompletionService;
use App\Services\Finance\WalletLockService;
use Illuminate\Support\Facades\DB;

/**
 * Settlement glue between a provider-verified bank slip and the canonical deposit
 * pipeline (DepositCompletionService + DepositIntegrityGuard).
 *
 * WHY THIS CLASS EXISTS
 * A bank-transfer deposit started through PaymentInitiationService is stored with
 * its own checkout reference — `provider_reference = BANK-SLIP-<reference_number>` —
 * and with exactly one pending Payment row carrying the same `gateway_reference`.
 * BankSlipVerificationService and DepositSlipVerificationResource, however, only
 * accepted a deposit whose provider_reference was null or equal to the slip's
 * transaction reference, and then completed it with the slip's transaction
 * reference. For a deposit created by the real initiation flow neither held:
 *
 *   - the slip was never matched to the player's pending deposit
 *     ("deposit_mismatch" / "matching_pending_deposit_not_found"), and
 *   - even when staff forced the match, DepositIntegrityGuard::reference() refuses
 *     any reference that differs from the one stored on the deposit, and
 *     DepositIntegrityGuard::payment() requires the deposit's Payment to be
 *     Captured, which nothing on the slip path ever did.
 *
 * So a player who paid by bank transfer could not be credited by either the
 * automatic or the staff route.
 *
 * WHAT IT DOES (same shape as ManualWalletDepositSettlementService, which is
 * the pattern this repository already uses for bKash/Nagad):
 *   1. If the deposit has no reference yet, or already carries the slip's own
 *      reference, it behaves exactly as before: DepositCompletionService::complete()
 *      is called with the slip's reference. Nothing changes for such deposits.
 *   2. If the deposit carries its own checkout reference, the single Payment row
 *      for that deposit is locked and proven (state, reference, method, owner),
 *      marked Captured, and the deposit is completed with the deposit's OWN
 *      reference. The slip's transaction reference is kept only as a hash in the
 *      Payment marker and in the ledger metadata, so the audit trail still ties
 *      the credit to the slip; the slip itself stays protected from reuse by the
 *      unique `deposit_slip_verifications.trans_ref`.
 *   3. Any other stored reference is refused.
 *
 * It must run inside the caller's database transaction. It never credits by
 * itself: the balanced double entry and the balance move remain exclusively in
 * DepositCompletionService.
 */
final class BankSlipDepositSettlement
{
    /** Prefix PaymentInitiationService puts in front of the deposit reference number. */
    public const REFERENCE_PREFIX = 'BANK-SLIP-';

    /** Key under which the capture is recorded in Payment::$metadata. */
    public const MARKER = 'bank_slip_settlement';

    /** The checkout reference a bank-transfer deposit is created with. */
    public static function ownReference(Deposit $deposit): string
    {
        $number = (string) $deposit->reference_number;

        return $number === '' ? '' : self::REFERENCE_PREFIX.$number;
    }

    /**
     * Whether a deposit's stored provider reference allows it to be credited from
     * a slip carrying $transRef: nothing stored yet, the slip's own reference, or
     * the deposit's own checkout reference. Anything else is somebody else's.
     */
    public static function referenceCompatible(Deposit $deposit, string $transRef): bool
    {
        $stored = $deposit->provider_reference;
        if ($stored === null || $stored === $transRef) {
            return true;
        }

        $own = self::ownReference($deposit);

        return $own !== '' && $stored === $own;
    }

    /**
     * Complete an APPROVED deposit from a verified slip.
     *
     * @param  array<string, mixed>  $metadata  merged into the ledger transaction metadata
     * @return array<string, mixed>  the DepositCompletionService::complete() outcome
     *
     * @throws FinancialException
     */
    public function complete(
        Deposit $approvedDeposit,
        string $transRef,
        string $description,
        array $metadata,
        ?int $actorUserId = null,
        ?DepositCompletionService $completion = null,
    ): array {
        if (DB::transactionLevel() < 1) {
            throw FinancialException::withCode(
                'slip_settlement_requires_transaction',
                'A slip-backed deposit can only be settled inside the caller\'s database transaction.',
            );
        }

        $completion ??= app(DepositCompletionService::class);
        $options = [
            'provider' => PaymentMethod::BankTransfer->value,
            'provider_reference' => $transRef,
            'description' => $description,
            'metadata' => $metadata,
        ];

        // 1. Unchanged behaviour: no reference yet, or the slip's own reference.
        $stored = $approvedDeposit->provider_reference;
        if ($stored === null || $stored === $transRef) {
            return $completion->complete($approvedDeposit, options: $options);
        }

        // 3. A reference that is neither ours nor the slip's.
        $own = self::ownReference($approvedDeposit);
        if ($own === '' || $stored !== $own) {
            throw FinancialException::withCode('slip_deposit_no_longer_creditable', 'The matched deposit carries a different provider reference and requires manual review.');
        }

        // 2. The deposit's own checkout reference: prove and capture its Payment.
        // Lock order matches the canonical services: wallet first, then the rows that belong to the deposit.
        app(WalletLockService::class)->lock((int) $approvedDeposit->wallet_id);

        $payments = Payment::query()
            ->where('payable_type', Deposit::class)
            ->where('payable_id', $approvedDeposit->getKey())
            ->lockForUpdate()
            ->get();
        $payment = $payments->count() === 1 ? $payments->first() : null;

        if (! $payment instanceof Payment
            || ! in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Authorized], true)
            || $payment->gateway_reference !== $stored
            || $payment->method !== PaymentMethod::BankTransfer
            || $payment->method !== $approvedDeposit->method
            || (int) $payment->user_id !== (int) $approvedDeposit->user_id) {
            throw FinancialException::withCode(
                'slip_payment_unproven',
                'The checkout record for this deposit cannot be proven. Nothing was credited; manual review is required.',
            );
        }

        $slipHash = hash('sha256', $transRef);

        $payment->status = PaymentStatus::Captured;
        $payment->captured_at = now();
        $paymentMetadata = is_array($payment->metadata) ? $payment->metadata : [];
        $paymentMetadata[self::MARKER] = [
            'slip_trans_ref_hash' => $slipHash,
            'actor_id' => $actorUserId,
            'at' => now()->toIso8601String(),
        ];
        $payment->metadata = $paymentMetadata;
        $payment->save();

        $options['provider_reference'] = $stored;
        $options['metadata'] = array_merge($metadata, ['slip_trans_ref_hash' => $slipHash]);

        return $completion->complete($approvedDeposit, options: $options);
    }
}
