<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Enums\WithdrawalStatus;
use App\Exceptions\WithdrawalException;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Compliance\WithdrawalKycCumulativeGate;

/**
 * What a member may ask for over time (WithdrawalService::request() calls it, inside its transaction):
 *
 *   1. the daily request limit - finance.withdrawal.daily_request_limit (default 3 in 24 hours; 0 = no limit);
 *   2. the KYC threshold over the member's total withdrawals (Compliance\WithdrawalKycCumulativeGate).
 *
 * lockMember() takes the member's user row FIRST (before the wallet row, the same order CashbackClaimService uses), so two
 * requests from the same member - even from different wallets - are checked one after the other and cannot both slip under
 * a limit. A rejected, failed or cancelled request does not use up the day's allowance.
 */
class WithdrawalVelocityGuard
{
    public const DEFAULT_DAILY_LIMIT = 3;

    public const ERROR_DAILY_LIMIT = 'withdrawal_daily_limit_exceeded';

    /** Pure: null = no limit; not configured or invalid = the default; 0 = no limit; n >= 1 = n. */
    public static function dailyLimitFrom(mixed $raw): ?int
    {
        if ($raw === null) {
            return self::DEFAULT_DAILY_LIMIT;
        }

        if (is_int($raw) || (is_string($raw) && preg_match('/\A[0-9]{1,4}\z/D', $raw) === 1)) {
            $n = (int) $raw;

            return $n === 0 ? null : ($n > 0 ? $n : self::DEFAULT_DAILY_LIMIT);
        }

        return self::DEFAULT_DAILY_LIMIT;
    }

    public function dailyLimit(): ?int
    {
        return self::dailyLimitFrom(config('finance.withdrawal.daily_request_limit'));
    }

    /** Must run inside the request transaction. */
    public function lockMember(int $userId): void
    {
        User::query()->whereKey($userId)->lockForUpdate()->value('id');
    }

    /**
     * @throws WithdrawalException daily limit
     * @throws \App\Exceptions\FinancialException cumulative KYC rule
     */
    public function assertAllowed(User $user, Money $amount): void
    {
        $this->assertDailyLimit($user);

        app(WithdrawalKycCumulativeGate::class)->assertCanRequest($user, $amount->toString(), $amount->currency());
    }

    public function assertDailyLimit(User $user): void
    {
        $limit = $this->dailyLimit();

        if ($limit === null) {
            return;
        }

        $since = now()->subDay();

        $used = Withdrawal::query()
            ->withTrashed()
            ->where('user_id', (int) $user->getKey())
            ->whereNotIn('status', [WithdrawalStatus::Rejected->value, WithdrawalStatus::Failed->value, WithdrawalStatus::Cancelled->value])
            ->where(static function ($window) use ($since): void {
                $window->where('requested_at', '>=', $since)
                    ->orWhere(static function ($legacy) use ($since): void {
                        $legacy->whereNull('requested_at')->where('created_at', '>=', $since);
                    });
            })
            ->count();

        if ($used >= $limit) {
            throw WithdrawalException::withReason(
                sprintf('You have reached the limit of %d withdrawal requests in 24 hours. Please try again later.', $limit),
                self::ERROR_DAILY_LIMIT,
                ['user_id' => (int) $user->getKey(), 'limit' => $limit, 'used' => $used],
            );
        }
    }
}
