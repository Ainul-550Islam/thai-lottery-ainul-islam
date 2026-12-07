<?php

declare(strict_types=1);

namespace Tests\Feature\Kyc\Poc;

use App\Enums\WithdrawalStatus;
use App\Exceptions\WithdrawalException;
use App\Models\User;
use App\Services\Finance\WithdrawalVelocityGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Kyc\Poc\Concerns\MakesWithdrawalRows;
use Tests\TestCase;

/**
 * GAP 3 (fixed): finance.withdrawal.daily_request_limit is enforced (rolling 24 hours, per member).
 * WithdrawalService::request() calls WithdrawalVelocityGuard::assertAllowed() on every fresh request, under the member's row lock.
 */
final class KycGapDailyRequestLimitIsNotEnforcedPocTest extends TestCase
{
    use MakesWithdrawalRows;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['finance.withdrawal.daily_request_limit' => 3]);
    }

    public function test_the_fourth_request_in_24_hours_is_refused(): void
    {
        $user = User::factory()->create();
        $guard = app(WithdrawalVelocityGuard::class);

        foreach ([1, 2, 3] as $i) {
            $guard->assertDailyLimit($user);
            $this->makeWithdrawal($user, '1000.00');
        }

        try {
            $guard->assertDailyLimit($user);
        } catch (WithdrawalException $e) {
            $this->assertSame('withdrawal_daily_limit_exceeded', $e->errorCode());

            return;
        }

        $this->fail('GAP: a fourth withdrawal request in 24 hours was allowed.');
    }

    public function test_rejected_failed_and_cancelled_requests_do_not_use_up_the_day(): void
    {
        $user = User::factory()->create();
        $this->makeWithdrawal($user, '1000.00', WithdrawalStatus::Rejected);
        $this->makeWithdrawal($user, '1000.00', WithdrawalStatus::Failed);
        $this->makeWithdrawal($user, '1000.00', WithdrawalStatus::Cancelled);
        $this->makeWithdrawal($user, '1000.00');

        app(WithdrawalVelocityGuard::class)->assertDailyLimit($user);
        $this->addToAssertionCount(1);
    }

    public function test_requests_older_than_24_hours_do_not_count(): void
    {
        $user = User::factory()->create();

        foreach ([1, 2, 3] as $i) {
            $this->makeWithdrawal($user, '1000.00', WithdrawalStatus::Completed, now()->subHours(25));
        }

        app(WithdrawalVelocityGuard::class)->assertDailyLimit($user);
        $this->addToAssertionCount(1);
    }

    public function test_the_limit_is_per_member(): void
    {
        $busy = User::factory()->create();
        $other = User::factory()->create();

        foreach ([1, 2, 3] as $i) {
            $this->makeWithdrawal($busy, '1000.00');
        }

        app(WithdrawalVelocityGuard::class)->assertDailyLimit($other);
        $this->addToAssertionCount(1);
    }

    public function test_zero_means_no_limit(): void
    {
        config(['finance.withdrawal.daily_request_limit' => 0]);

        $user = User::factory()->create();

        foreach ([1, 2, 3, 4, 5] as $i) {
            $this->makeWithdrawal($user, '1000.00');
        }

        app(WithdrawalVelocityGuard::class)->assertDailyLimit($user);
        $this->addToAssertionCount(1);
    }

    public function test_the_guard_is_wired_into_the_request_path(): void
    {
        $source = (string) file_get_contents(base_path('app/Services/Finance/WithdrawalService.php'));

        $this->assertStringContainsString('WithdrawalVelocityGuard::class)->assertAllowed', $source, 'WithdrawalService::request() must call the guard.');
        $this->assertStringContainsString('WithdrawalVelocityGuard::class)->lockMember', $source);

        $hold = (string) file_get_contents(base_path('app/Services/Finance/WithdrawalRequestWithHoldService.php'));
        $this->assertStringContainsString('WithdrawalVelocityGuard::class)->lockMember', $hold);
    }
}
