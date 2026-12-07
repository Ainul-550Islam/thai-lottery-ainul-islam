<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Enums\Currency;
use App\Enums\DepositStatus;
use App\Exceptions\FinancialException;
use App\Models\Deposit;
use App\Models\Wallet;
use App\Services\Withdrawal\WithdrawalKycGateService;

/**
 * A member without a verified identity document may deposit only up to a daily amount.
 *
 * WHERE THE NUMBER COMES FROM: the project's own tier matrix (the old Services/Kyc/KycVerificationService::LIMITS, tier 0 =
 * "daily_deposit" 5000 THB) stated it, but nothing ever enforced it (that class was never called). It is now a live rule and the
 * default below is that same figure.
 *
 * RULE: the member's own deposits in the last 24 hours (rejected / failed / cancelled / refunded ones are not counted) plus the
 * request in hand must not exceed the limit, unless the member is identity-verified (KycIdentityEvidence, same answer as the
 * withdrawal gate). It runs for a FRESH deposit request only, under the player lock DepositService already takes; it is NOT applied
 * to settling a TrueMoney voucher that the provider has already consumed (the member's money is already taken; refusing then
 * would strand it).
 *
 * CONFIG (config/finance.php, `deposit`): kyc_unverified_daily_limit - decimal string, THB. Default '5000.00'. '0' = rule off.
 * An unreadable value falls back to the default (strict), never to "off".
 */
class DepositKycGuard
{
    public const DEFAULT_LIMIT = '5000.00';

    public const CODE = 'deposit_kyc_limit_exceeded';

    /** Pure: null = rule off; a positive amount = that limit; unconfigured or unreadable = the default. */
    public static function limitFrom(mixed $raw): ?string
    {
        if ($raw === null) {
            return self::DEFAULT_LIMIT;
        }

        if (is_int($raw) || is_string($raw)) {
            $text = trim((string) $raw);

            if (preg_match('/\A[0-9]{1,12}(?:\.[0-9]{1,2})?\z/D', $text) === 1) {
                $normal = bcadd($text, '0.00', 2);

                return bccomp($normal, '0.00', 2) === 0 ? null : $normal;
            }
        }

        return self::DEFAULT_LIMIT;
    }

    /** Pure: is the member's 24-hour total, with this request, still within the limit? (equal is allowed, as in the tier matrix) */
    public static function withinLimit(string $prior, string $amount, string $limit): bool
    {
        return bccomp(bcadd(bcadd($prior, '0.00', 2), bcadd($amount, '0.00', 2), 2), bcadd($limit, '0.00', 2), 2) <= 0;
    }

    public function limit(): ?string
    {
        return self::limitFrom(config('finance.deposit.kyc_unverified_daily_limit'));
    }

    /**
     * @throws FinancialException code 'deposit_kyc_limit_exceeded'
     */
    public function assertAllowed(Wallet $wallet, Money $amount): void
    {
        $limit = $this->limit();

        if ($limit === null) {
            return;
        }

        $userId = (int) $wallet->user_id;
        $currency = $amount->currency();

        $prior = $this->priorTotal($userId, $currency);

        if (self::withinLimit($prior, $amount->toString(), $limit)) {
            return;
        }

        $standing = app(WithdrawalKycGateService::class)->kycStandingFor($userId);

        if ($standing['state'] === 'verified') {
            return;
        }

        throw FinancialException::withCode(self::CODE, sprintf(
            'Deposits are limited to %s %s in 24 hours until identity verification is complete (already requested: %s %s). KYC standing: %s.',
            $limit,
            $currency->value,
            $prior,
            $currency->value,
            (string) $standing['state'],
        ), [
            'user_id' => $userId,
            'amount' => $amount->toString(),
            'currency' => $currency->value,
            'prior_total' => $prior,
            'limit' => $limit,
            'kyc_status' => (string) $standing['state'],
        ]);
    }

    public function priorTotal(int $userId, Currency $currency): string
    {
        $uncounted = [
            DepositStatus::Rejected->value,
            DepositStatus::Failed->value,
            DepositStatus::Cancelled->value,
            DepositStatus::Refunded->value,
        ];

        $total = '0.00';

        $rows = Deposit::query()
            ->withTrashed()
            ->where('user_id', $userId)
            ->where('currency', $currency->value)
            ->whereNotIn('status', $uncounted)
            ->where('created_at', '>=', now()->subDay())
            ->get(['id', 'amount']);

        foreach ($rows as $row) {
            $value = $row->amount;
            $total = bcadd($total, is_string($value) && preg_match('/\A[0-9]{1,18}(?:\.[0-9]{1,2})?\z/D', $value) === 1
                ? bcadd($value, '0.00', 2)
                : number_format((float) $value, 2, '.', ''), 2);
        }

        return $total;
    }
}
