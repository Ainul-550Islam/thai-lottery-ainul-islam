<?php

declare(strict_types=1);

namespace App\Services\Compliance;

use App\Enums\AuditAction;
use App\Enums\Currency;
use App\Enums\RiskLevel;
use App\Enums\WithdrawalStatus;
use App\Exceptions\FinancialException;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Withdrawal\WithdrawalKycGateService as ApprovalLaneGate;

/**
 * KYC threshold over a member's TOTAL withdrawals, not one request at a time.
 *
 * WHY: Compliance\WithdrawalKycGateService judges each request alone (amount >= threshold). An unverified member could take
 * 4999.99, again and again, and never meet the rule. This class adds the missing memory: the member's earlier withdrawals
 * (rejected / failed / cancelled ones are not money that left, so they are not counted) inside a rolling window, plus the
 * request in hand, must stay BELOW the threshold unless the member is verified.
 *
 * Two lanes use it, the same rule in both:
 *   - request time:  assertCanRequest()  - called by WithdrawalService::request() under the member's row lock, after the
 *                    idempotent-replay check (a replay is never refused by its own earlier copy).
 *   - approval time: isMandatoryForWithdrawal() - called by Withdrawal\WithdrawalKycGateService::isMandatoryFor(), so a
 *                    request that was created before this rule (or by any other path) is still held for KYC.
 *
 * CONFIG (config/finance.php, `withdrawal`):
 *   kyc_gate_cumulative_enabled  bool, default true
 *   kyc_gate_window_days         int, default 30; 0 = the member's whole history; an invalid value = whole history (strictest)
 */
class WithdrawalKycCumulativeGate
{
    public const CODE = 'kyc_gate_withdrawal_denied';

    public const DEFAULT_WINDOW_DAYS = 30;

    public function isEnabled(): bool
    {
        return (bool) config('finance.withdrawal.kyc_gate_cumulative_enabled', true)
            && (bool) config('finance.withdrawal.kyc_gate_enabled', true);
    }

    /** Pure: null (not configured) = default; a non-negative integer = itself; anything else = 0 (whole history). */
    public static function windowDaysFrom(mixed $raw): int
    {
        if ($raw === null) {
            return self::DEFAULT_WINDOW_DAYS;
        }

        if (is_int($raw)) {
            return $raw >= 0 ? $raw : 0;
        }

        if (is_string($raw) && preg_match('/\A[0-9]{1,5}\z/D', $raw) === 1) {
            return (int) $raw;
        }

        return 0;
    }

    /** Pure: do earlier withdrawals plus this one reach the threshold? */
    public static function crossesThreshold(string $prior, string $amount, string $threshold): bool
    {
        return bccomp(bcadd(bcadd($prior, '0.00', 2), bcadd($amount, '0.00', 2), 2), bcadd($threshold, '0.00', 2), 2) >= 0;
    }

    public function windowDays(): int
    {
        return self::windowDaysFrom(config('finance.withdrawal.kyc_gate_window_days'));
    }

    /**
     * Sum of the member's counted withdrawals in the window, same currency. With $before, only rows older than that
     * withdrawal (by id) - the approval lane asks "what had this member already taken when this one was asked?".
     */
    public function priorTotal(int $userId, Currency $currency, ?Withdrawal $before = null): string
    {
        $query = Withdrawal::query()
            ->withTrashed()
            ->where('user_id', $userId)
            ->where('currency', $currency->value)
            ->whereNotIn('status', self::uncountedStatuses());

        $days = $this->windowDays();

        if ($days > 0) {
            $cutoff = now()->subDays($days);
            $query->where(static function ($window) use ($cutoff): void {
                $window->where('requested_at', '>=', $cutoff)
                    ->orWhere(static function ($legacy) use ($cutoff): void {
                        $legacy->whereNull('requested_at')->where('created_at', '>=', $cutoff);
                    });
            });
        }

        if ($before instanceof Withdrawal) {
            $query->where('id', '<', (int) $before->getKey());
        }

        $total = '0.00';

        foreach ($query->get(['id', 'amount']) as $row) {
            $total = bcadd($total, self::money($row->amount), 2);
        }

        return $total;
    }

    /**
     * @throws FinancialException code 'kyc_gate_withdrawal_denied'
     */
    public function assertCanRequest(User $user, string $amount, Currency $currency): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $single = app(WithdrawalKycGateService::class);

        // A request that alone reaches the threshold is already decided by the per-request gate.
        if ($single->requiresKyc($amount, $currency)) {
            return;
        }

        $prior = $this->priorTotal((int) $user->getKey(), $currency);

        if (! self::crossesThreshold($prior, $amount, $single->threshold())) {
            return;
        }

        $standing = app(ApprovalLaneGate::class)->kycStandingFor((int) $user->getKey());

        if ($standing['state'] === 'verified') {
            return;
        }

        $days = $this->windowDays();
        $message = sprintf(
            'Withdrawal of %s %s would bring your withdrawals %s to %s %s, at or above the %s %s verification threshold; KYC standing is %s. '
            .'Complete identity verification to withdraw more.',
            $amount,
            $currency->value,
            $days > 0 ? sprintf('in the last %d days', $days) : 'so far',
            bcadd($prior, bcadd($amount, '0.00', 2), 2),
            $currency->value,
            $single->threshold(),
            $currency->value,
            (string) $standing['state'],
        );

        $this->recordRefusal($user, $amount, $currency, $prior, (string) $standing['state'], $message);

        throw FinancialException::withCode(self::CODE, $message, [
            'user_id' => (int) $user->getKey(),
            'amount' => $amount,
            'currency' => $currency->value,
            'kyc_status' => (string) $standing['state'],
            'threshold' => $single->threshold(),
            'prior_total' => $prior,
            'window_days' => $days,
            'rule' => 'cumulative',
        ]);
    }

    /** Approval lane: with this withdrawal, had the member's total reached the threshold? */
    public function isMandatoryForWithdrawal(Withdrawal $withdrawal): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $currency = $withdrawal->currency instanceof Currency ? $withdrawal->currency : Currency::tryFrom((string) $withdrawal->currency);

        if (! $currency instanceof Currency) {
            return true; // a row whose currency cannot be read gets the strict answer
        }

        $threshold = app(WithdrawalKycGateService::class)->threshold();

        return self::crossesThreshold(
            $this->priorTotal((int) $withdrawal->user_id, $currency, $withdrawal),
            self::money($withdrawal->amount),
            $threshold,
        );
    }

    /** @return list<string> */
    private static function uncountedStatuses(): array
    {
        return [WithdrawalStatus::Rejected->value, WithdrawalStatus::Failed->value, WithdrawalStatus::Cancelled->value];
    }

    private static function money(mixed $value): string
    {
        if (is_string($value) && preg_match('/\A[0-9]{1,18}(?:\.[0-9]{1,2})?\z/D', $value) === 1) {
            return bcadd($value, '0.00', 2);
        }

        return number_format((float) $value, 2, '.', '');
    }

    private function recordRefusal(User $user, string $amount, Currency $currency, string $prior, string $standing, string $message): void
    {
        if (! (bool) config('finance.withdrawal.kyc_gate_audit', true)) {
            return;
        }

        $log = new AuditLog;

        $log->fill([
            'user_id' => (int) $user->getKey(),
            'action' => AuditAction::Update,
            'risk_level' => RiskLevel::Medium,
            'auditable_type' => User::class,
            'auditable_id' => $user->getKey(),
            'description' => $message,
            'metadata' => [
                'amount' => $amount,
                'currency' => $currency->value,
                'kyc_status' => $standing,
                'prior_total' => $prior,
                'window_days' => $this->windowDays(),
                'gate' => 'withdrawal_kyc_cumulative',
            ],
        ]);

        $log->save();
    }
}
