<?php

declare(strict_types=1);

namespace Tests\Feature\Kyc\Verify;

use App\Enums\Currency;
use App\Enums\DepositStatus;
use App\Enums\KycDocumentType;
use App\Exceptions\FinancialException;
use App\Models\Deposit;
use App\Models\KycDocument;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Finance\DepositKycGuard;
use App\Services\Finance\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The unverified-member deposit ceiling: DepositKycGuard, called by DepositService::requestDeposit() for fresh requests.
 * Before this, nothing in the project limited what an unverified member could deposit.
 */
final class DepositKycGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['finance.deposit.kyc_unverified_daily_limit' => '5000.00']);
    }

    private function wallet(User $user): Wallet
    {
        return Wallet::query()->where('user_id', $user->id)->where('currency', Currency::THB->value)->first()
            ?? Wallet::factory()->create(['user_id' => $user->id]);
    }

    private function deposit(User $user, string $amount, DepositStatus $status = DepositStatus::Pending, ?\Illuminate\Support\Carbon $at = null): void
    {
        $attributes = [
            'user_id' => $user->id,
            'wallet_id' => $this->wallet($user)->id,
            'amount' => $amount,
            'net_amount' => $amount,
            'status' => $status,
        ];

        if ($at !== null) {
            $attributes['created_at'] = $at;
        }

        Deposit::factory()->create($attributes);
    }

    private function assertRefused(User $user, string $amount): void
    {
        try {
            app(DepositKycGuard::class)->assertAllowed($this->wallet($user), Money::of($amount, Currency::THB));
        } catch (FinancialException $e) {
            $this->assertSame('deposit_kyc_limit_exceeded', $e->errorCode());

            return;
        }

        $this->fail('GAP: an unverified member went over the daily deposit ceiling.');
    }

    private function assertAllowed(User $user, string $amount): void
    {
        app(DepositKycGuard::class)->assertAllowed($this->wallet($user), Money::of($amount, Currency::THB));
        $this->addToAssertionCount(1);
    }

    public function test_an_unverified_member_may_deposit_up_to_the_ceiling_in_24_hours_and_not_a_satang_more(): void
    {
        $user = User::factory()->create();
        $this->deposit($user, '3000.00');

        $this->assertAllowed($user, '2000.00');
        $this->assertRefused($user, '2000.01');
    }

    public function test_rejected_failed_cancelled_and_refunded_deposits_do_not_count(): void
    {
        $user = User::factory()->create();

        foreach ([DepositStatus::Rejected, DepositStatus::Failed, DepositStatus::Cancelled, DepositStatus::Refunded] as $status) {
            $this->deposit($user, '4000.00', $status);
        }

        $this->assertAllowed($user, '5000.00');
    }

    public function test_deposits_older_than_24_hours_do_not_count(): void
    {
        $user = User::factory()->create();
        $this->deposit($user, '4900.00', DepositStatus::Confirmed, now()->subHours(25));

        $this->assertAllowed($user, '5000.00');
    }

    public function test_a_verified_identity_document_lifts_the_ceiling(): void
    {
        $user = User::factory()->create();
        KycDocument::factory()->verified()->create(['user_id' => $user->id, 'document_type' => KycDocumentType::Passport]);
        $this->deposit($user, '4000.00');

        $this->assertAllowed($user, '40000.00');
    }

    public function test_a_verified_proof_of_address_alone_does_not_lift_it(): void
    {
        $user = User::factory()->create();
        KycDocument::factory()->verified()->create(['user_id' => $user->id, 'document_type' => KycDocumentType::ProofOfAddress]);

        $this->assertRefused($user, '5000.01');
    }

    public function test_the_ceiling_is_per_member(): void
    {
        $busy = User::factory()->create();
        $other = User::factory()->create();
        $this->deposit($busy, '5000.00');

        $this->assertAllowed($other, '5000.00');
    }

    public function test_zero_switches_the_rule_off(): void
    {
        config(['finance.deposit.kyc_unverified_daily_limit' => '0']);

        $user = User::factory()->create();
        $this->deposit($user, '5000.00');

        $this->assertAllowed($user, '40000.00');
    }

    public function test_the_guard_is_wired_into_fresh_requests_but_not_into_voucher_settlement(): void
    {
        $source = (string) file_get_contents(base_path('app/Services/Finance/DepositService.php'));

        $this->assertMatchesRegularExpression(
            '/if \(\$confirmedVoucherUserId === null\) \{\s+app\(DepositKycGuard::class\)->assertAllowed\(\$lockedWallet, \$amount\);\s+\}/',
            $source,
            'The guard must run only when there is no confirmed voucher (the provider already took that money).',
        );
    }
}
