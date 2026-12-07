<?php

declare(strict_types=1);

namespace Tests\Feature\Kyc\Verify\Concerns;

use App\Enums\Currency;
use App\Enums\PaymentMethod;
use App\Enums\WithdrawalStatus;
use App\Models\User;
use App\Models\Wallet;
use App\Models\Withdrawal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Plain withdrawal rows for the KYC regression tests (no hold, no ledger: only what the gates read). */
trait MakesWithdrawalRows
{
    protected function makeWithdrawal(User $user, string $amount, WithdrawalStatus $status = WithdrawalStatus::Pending, ?Carbon $requestedAt = null): Withdrawal
    {
        $wallet = Wallet::query()->where('user_id', $user->id)->where('currency', Currency::THB->value)->first()
            ?? Wallet::factory()->create(['user_id' => $user->id]);

        $row = new Withdrawal;
        $row->forceFill([
            'uuid' => (string) Str::uuid(),
            'reference_number' => 'WDT'.strtoupper(Str::random(12)),
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'method' => PaymentMethod::Manual,
            'status' => $status,
            'currency' => Currency::THB,
            'amount' => $amount,
            'fee' => '0.00',
            'net_amount' => $amount,
            'requested_at' => $requestedAt ?? now(),
        ])->save();

        return $row;
    }
}
