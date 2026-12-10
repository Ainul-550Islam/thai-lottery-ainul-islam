<?php

declare(strict_types=1);

namespace Tests\Feature\Loyalty;

use App\Exceptions\FinancialException;
use App\Models\FinancialTransaction;
use App\Models\User;
use App\Services\Loyalty\LoyaltyPointsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesEligiblePlayer;
use Tests\TestCase;

/**
 * The real-money switch in front of LoyaltyPointsService::redeemReward().
 *
 * A loyalty reward credits the bonus wallet through the same ledger engine as every other
 * credit, and that engine does not ask the switch, so the service has to: "closed means
 * nothing moves, for any subject, at any amount". The only caller is the member web route
 * (POST /member/rewards/loyalty/redeem), which catches FinancialException and flashes its
 * message, so a closed switch shows the member a message and never a 500.
 *
 * Only the refusal is pinned here. A successful redemption needs earned points and a
 * configured reward, and what it posts (an Adjustment, like every promotional credit) is
 * covered for coupons in CouponRedemptionRealMoneyGateTest.
 */
final class LoyaltyRedemptionRealMoneyGateTest extends TestCase
{
    use MakesEligiblePlayer;
    use RefreshDatabase;

    public function test_a_closed_switch_refuses_before_any_lookup_and_writes_nothing(): void
    {
        $member = $this->makeEligiblePlayer(User::factory()->create());

        config(['real_money.enabled' => false, 'conversion_tooling.loyalty.enabled' => true]);

        $transactionsBefore = FinancialTransaction::query()->count();

        try {
            // The reward key is one that does not exist on purpose: the switch is asked first.
            app(LoyaltyPointsService::class)->redeemReward($member, 'no-such-reward');

            $this->fail('A closed real-money switch must refuse the redemption.');
        } catch (FinancialException $exception) {
            $this->assertSame('real_money_disabled', $exception->errorCode());
        }

        $this->assertDatabaseCount('loyalty_reward_redemptions', 0);
        $this->assertSame(
            $transactionsBefore,
            FinancialTransaction::query()->count(),
            'a closed switch must not write a ledger transaction',
        );
    }

    public function test_the_real_money_switch_is_asked_before_the_loyalty_feature_switch(): void
    {
        $member = $this->makeEligiblePlayer(User::factory()->create());

        config(['real_money.enabled' => false, 'conversion_tooling.loyalty.enabled' => false]);

        try {
            app(LoyaltyPointsService::class)->redeemReward($member, 'no-such-reward');

            $this->fail('A closed real-money switch must refuse the redemption.');
        } catch (FinancialException $exception) {
            $this->assertSame('real_money_disabled', $exception->errorCode());
        }
    }
}
