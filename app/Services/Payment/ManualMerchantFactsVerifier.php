<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Exceptions\FinancialException;
use InvalidArgumentException;

/**
 * Checks what a member of staff READ in the bKash/Nagad merchant app against what the system holds.
 *
 * THE GAP THIS CLOSES
 * Every other deposit rail compares the amount a provider reports with the amount of the deposit (the slip
 * rail, the callbacks and the checkout all use bccomp on it). The manual mobile-wallet rail never did: staff
 * typed a TrxID, the service checked it equalled the one the player had submitted - a string the same screen
 * displayed a line above - and the wallet was credited with the amount the PLAYER had asked for, whatever
 * had actually arrived. A short payment, or a genuine TrxID that belongs to somebody else's payment, was
 * credited in full unless the operator happened to look.
 *
 * WHAT IT CHECKS
 *   - the amount staff read in the merchant app equals the deposit amount, to the paisa (BCMath, no floats);
 *   - the sender number staff read in the merchant app equals the one the player submitted. A TrxID that is
 *     real but was paid by a different number is exactly how one player claims another's payment.
 * Both values are typed by staff from the merchant app. The screen no longer shows them, but the deposit
 * record still does, so this is a control against mistakes, short payments and borrowed TrxIDs - it cannot
 * stop an operator who deliberately copies the expected values. Staff accountability stays in the audit trail.
 *
 * WHERE IT IS MANDATORY
 * $required is true wherever real-money enforcement applies (production). Elsewhere a missing value is
 * accepted so existing callers and tests keep working, but a value that IS given must always match.
 *
 * A refusal credits nothing and writes nothing: the caller has not touched the ledger yet.
 */
final class ManualMerchantFactsVerifier
{
    /**
     * @return array{received_amount: ?string, sender_number: ?string} the normalised values that matched,
     *                                                                   null where optional and not given
     *
     * @throws FinancialException manual_settlement_amount_required | _amount_invalid | _amount_mismatch
     *                            | manual_settlement_sender_required | _sender_invalid | _sender_mismatch
     */
    public function assertMatches(
        string $depositAmount,
        string $claimedSender,
        ?string $receivedAmount,
        ?string $verifiedSender,
        bool $required,
    ): array {
        return [
            'received_amount' => $this->amount($depositAmount, $receivedAmount, $required),
            'sender_number' => $this->sender($claimedSender, $verifiedSender, $required),
        ];
    }

    private function amount(string $depositAmount, ?string $typed, bool $required): ?string
    {
        $typed = $typed === null ? '' : str_replace([',', ' '], '', trim($typed));

        if ($typed === '') {
            if ($required) {
                throw FinancialException::withCode(
                    'manual_settlement_amount_required',
                    'Enter the amount you read in the merchant app. Nothing was credited.',
                );
            }

            return null;
        }

        try {
            $received = PaymentDecimalNormalizer::normalizePositive($typed, 2, 'received_amount');
            $expected = PaymentDecimalNormalizer::normalizeNonNegative($depositAmount, 2, 'deposit_amount');
        } catch (InvalidArgumentException) {
            throw FinancialException::withCode(
                'manual_settlement_amount_invalid',
                'The amount must be a positive number with at most two decimals, for example 1000 or 1000.00. Nothing was credited.',
            );
        }

        if (bccomp($received, $expected, 2) !== 0) {
            throw FinancialException::withCode(
                'manual_settlement_amount_mismatch',
                'The amount you read in the merchant app does not match this deposit. Nothing was credited.',
            );
        }

        return $received;
    }

    private function sender(string $claimedSender, ?string $typed, bool $required): ?string
    {
        $typed = $typed === null ? '' : trim($typed);

        if ($typed === '') {
            if ($required) {
                throw FinancialException::withCode(
                    'manual_settlement_sender_required',
                    'Enter the sender number you read in the merchant app. Nothing was credited.',
                );
            }

            return null;
        }

        $verified = ManualWalletDepositProofService::canonicalSender($typed);

        if ($verified === null) {
            throw FinancialException::withCode(
                'manual_settlement_sender_invalid',
                'The sender number must be a valid Bangladeshi mobile number. Nothing was credited.',
            );
        }

        $claimed = ManualWalletDepositProofService::canonicalSender($claimedSender);

        if ($claimed === null || ! hash_equals($claimed, $verified)) {
            throw FinancialException::withCode(
                'manual_settlement_sender_mismatch',
                'The sender number you read in the merchant app is not the one the player submitted. Nothing was credited.',
            );
        }

        return $verified;
    }
}
