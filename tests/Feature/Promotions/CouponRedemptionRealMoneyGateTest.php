<?php

declare(strict_types=1);

namespace Tests\Feature\Promotions;

use App\Enums\Currency;
use App\Enums\TransactionType;
use App\Enums\WalletType;
use App\Exceptions\FinancialException;
use App\Models\FinancialTransaction;
use App\Models\PromoCoupon;
use App\Models\User;
use App\Services\Promotions\CouponRedemptionService;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesEligiblePlayer;
use Tests\TestCase;

/**
 * The real-money switch in front of CouponRedemptionService::redeem().
 *
 * Two doors lead to that method: POST /member/rewards/coupons/redeem (the member web
 * route) and POST /api/v1/me/coupons/redeem (the mobile API). The wallet engine under
 * it does not ask the switch, so the service has to. GapApiSmokeTest proves the API
 * door; this proves the service itself, which is what the web door calls, so a closed
 * deployment cannot credit a coupon through either of them.
 *
 * It also pins the ledger type of a successful credit: FinancialTransactionType::Bonus
 * does not exist, and Adjustment is the case the rest of the application uses for a
 * promotional credit (cashback claim, bonus-cash fulfiller), so a coupon posts as one.
 */
final class CouponRedemptionRealMoneyGateTest extends TestCase
{
    use MakesEligiblePlayer;
    use RefreshDatabase;

    public function test_a_closed_switch_refuses_before_any_row_is_locked_or_credited(): void
    {
        $member = $this->makeEligiblePlayer(User::factory()->create());

        config(['real_money.enabled' => false, 'conversion_tooling.coupons.enabled' => true]);

        // A coupon that targets the Primary wallet: the credit that must never happen
        // while real money is switched off.
        PromoCoupon::query()->create([
            'code' => 'GATEPRIMARY50',
            'title' => 'Gate test (primary wallet)',
            'amount' => '50.00',
            'currency' => 'THB',
            'target_wallet_type' => 'primary',
            'per_user_limit' => 1,
            'max_redemptions' => 10,
        ]);

        $transactionsBefore = FinancialTransaction::query()->count();

        try {
            app(CouponRedemptionService::class)->redeem($member, 'gateprimary50', '127.0.0.1');

            $this->fail('A closed real-money switch must refuse the redemption.');
        } catch (FinancialException $exception) {
            $this->assertSame('real_money_disabled', $exception->errorCode());
        }

        $this->assertDatabaseCount('promo_coupon_redemptions', 0);
        $this->assertSame(0, (int) PromoCoupon::query()->where('code', 'GATEPRIMARY50')->value('redemptions_count'));
        $this->assertSame(
            $transactionsBefore,
            FinancialTransaction::query()->count(),
            'a closed switch must not write a ledger transaction',
        );
    }

    public function test_the_real_money_switch_is_asked_before_the_coupon_feature_switch(): void
    {
        $member = $this->makeEligiblePlayer(User::factory()->create());

        config(['real_money.enabled' => false, 'conversion_tooling.coupons.enabled' => false]);

        try {
            app(CouponRedemptionService::class)->redeem($member, 'ANY-CODE', null);

            $this->fail('A closed real-money switch must refuse the redemption.');
        } catch (FinancialException $exception) {
            $this->assertSame('real_money_disabled', $exception->errorCode());
        }
    }

    public function test_an_open_switch_credits_once_and_posts_the_credit_as_an_adjustment(): void
    {
        $member = $this->makeEligiblePlayer(User::factory()->create());

        config(['real_money.enabled' => true, 'conversion_tooling.coupons.enabled' => true]);

        PromoCoupon::query()->create([
            'code' => 'GATEOPEN50',
            'title' => 'Gate test (bonus wallet)',
            'amount' => '50.00',
            'currency' => 'THB',
            'target_wallet_type' => 'bonus',
            'per_user_limit' => 1,
            'max_redemptions' => 10,
        ]);

        $transactionsBefore = FinancialTransaction::query()->count();

        $redemption = app(CouponRedemptionService::class)->redeem($member, ' gateopen50 ', '127.0.0.1');

        $this->assertDatabaseCount('promo_coupon_redemptions', 1);
        $this->assertSame($transactionsBefore + 1, FinancialTransaction::query()->count(), 'exactly one ledger transaction');

        $transaction = FinancialTransaction::query()->findOrFail($redemption->financial_transaction_id);
        $this->assertSame(TransactionType::Adjustment, $transaction->type);

        $bonus = app(WalletService::class)->getOrCreateWallet($member, Currency::THB, WalletType::Bonus);
        $this->assertSame(0, bccomp((string) $bonus->refresh()->balance, '50.00', 2), 'the bonus wallet must hold exactly the granted 50.00');
    }
}
