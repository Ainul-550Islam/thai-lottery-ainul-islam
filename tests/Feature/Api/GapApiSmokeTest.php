<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\Currency;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\WalletType;
use App\Models\Bet;
use App\Models\Draw;
use App\Models\FinancialTransaction;
use App\Models\PromoCoupon;
use App\Models\SupportCase;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesEligiblePlayer;
use Tests\TestCase;

/**
 * End-to-end smoke test of the mobile-app parity endpoints, through the real
 * router, middleware stack, controllers, services and database.
 *
 * GapApiWiringTest proves the contracts on paper. This proves the same thing by
 * running them, with the owner-isolation and the money/ledger guarantees the
 * endpoints advertise:
 *   - support cases are owner-scoped, and the thread comes back with the reply;
 *   - betting analytics counts only the token owner's bets, with exact decimals;
 *   - a ledger transaction is readable by its owner only (anyone else: 404);
 *   - every endpoint refuses an anonymous caller;
 *   - the endpoints that depend on feature flags and service policy (push,
 *     testimonial) validate their input and reach their service without a
 *     server error.
 *
 * The coupon REDEEM endpoint credits a wallet, so it is exercised end to end,
 * refusals included: the age and legal-consent middleware, the real-money master
 * switch (closed = 503 "real_money_disabled", nothing credited, exactly like
 * cashback claim), every refusal CouponRedemptionService can throw with its stable
 * code and the message the API authors for it, and a real redemption that credits
 * the wallet exactly once. Coupons had no test of their own before this file.
 */
final class GapApiSmokeTest extends TestCase
{
    use MakesEligiblePlayer;
    use RefreshDatabase;

    public function test_a_support_case_round_trips_owner_scoped_and_returns_its_thread(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        Sanctum::actingAs($alice);

        $created = $this->postJson('/api/v1/me/support/cases', [
            'category' => 'payment',
            'priority' => 'normal',
            'subject' => 'Synthetic payment support case',
            'body' => 'Synthetic test body; no production payment is implied.',
        ])->assertCreated();

        $reference = (string) $created->json('data.case.reference');

        $this->assertNotSame('', $reference);
        $this->assertTrue($created->json('data.case.can_reply'));
        $this->assertCount(1, $created->json('data.case.messages'));
        $this->assertSame('member', $created->json('data.case.messages.0.from'));
        $this->assertSame('Synthetic test body; no production payment is implied.', $created->json('data.case.messages.0.body'));

        // Nothing that identifies the owner or an internal row leaves the API.
        $this->assertArrayNotHasKey('id', $created->json('data.case'));
        $this->assertArrayNotHasKey('owner_user_id', $created->json('data.case'));
        $this->assertArrayNotHasKey('sender_user_id', $created->json('data.case.messages.0'));

        $this->getJson('/api/v1/me/support/cases')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.reference', $reference);

        $show = $this->getJson('/api/v1/me/support/cases/'.$reference)->assertOk();
        $this->assertCount(1, $show->json('data.case.messages'));

        // The thread that comes back after a reply already contains the reply.
        $reply = $this->postJson('/api/v1/me/support/cases/'.$reference.'/reply', [
            'body' => 'Synthetic owner reply.',
        ])->assertCreated();

        $this->assertCount(2, $reply->json('data.case.messages'));
        $this->assertSame('member', $reply->json('data.case.messages.1.from'));
        $this->assertSame('Synthetic owner reply.', $reply->json('data.case.messages.1.body'));

        // Another member cannot tell this case exists, read it, or write to it.
        Sanctum::actingAs($bob);

        $this->getJson('/api/v1/me/support/cases/'.$reference)->assertNotFound();
        $this->postJson('/api/v1/me/support/cases/'.$reference.'/reply', [
            'body' => 'This cross-owner reply must not be accepted.',
        ])->assertNotFound();
        $this->getJson('/api/v1/me/support/cases')->assertOk()->assertJsonPath('data.total', 0);

        $this->assertDatabaseMissing('support_messages', ['body' => 'This cross-owner reply must not be accepted.']);
    }

    public function test_a_closed_support_case_refuses_a_reply_with_409(): void
    {
        $alice = User::factory()->create();

        Sanctum::actingAs($alice);

        $reference = (string) $this->postJson('/api/v1/me/support/cases', [
            'category' => 'payment',
            'priority' => 'normal',
            'subject' => 'Synthetic payment support case',
            'body' => 'Synthetic test body; no production payment is implied.',
        ])->assertCreated()->json('data.case.reference');

        SupportCase::query()
            ->where('public_reference', $reference)
            ->firstOrFail()
            ->forceFill(['status' => SupportCase::STATUS_CLOSED])
            ->save();

        $this->getJson('/api/v1/me/support/cases/'.$reference)
            ->assertOk()
            ->assertJsonPath('data.case.can_reply', false);

        $this->postJson('/api/v1/me/support/cases/'.$reference.'/reply', [
            'body' => 'This reply must be rejected after closure.',
        ])->assertStatus(409);

        $this->assertDatabaseMissing('support_messages', ['body' => 'This reply must be rejected after closure.']);
    }

    public function test_betting_analytics_counts_only_the_token_owners_bets(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $draw = Draw::factory()->open()->create(['scheduled_at' => now()->addHours(2)]);

        $mine = ['user_id' => $alice->getKey(), 'draw_id' => $draw->getKey(), 'currency' => 'THB', 'placed_at' => now()];
        $theirs = ['user_id' => $bob->getKey(), 'draw_id' => $draw->getKey(), 'currency' => 'THB', 'placed_at' => now()];

        Bet::factory()->count(2)->active()->create($mine);
        Bet::factory()->count(1)->won('120.00')->create($mine);
        Bet::factory()->count(4)->active()->create($theirs);

        Sanctum::actingAs($alice);

        $response = $this->getJson('/api/v1/me/analytics/betting?'.http_build_query([
            'from' => now()->subDay()->toDateString(),
            'to' => now()->addDay()->toDateString(),
            'interval' => 'day',
            'currency' => 'THB',
        ]))->assertOk();

        $this->assertSame('THB', $response->json('data.currency'));
        $this->assertSame(3, $response->json('data.totals.bets'));
        $this->assertSame(1, $response->json('data.totals.won'));
        $this->assertSame(2, $response->json('data.totals.active'));
        $this->assertSame(0, $response->json('data.totals.lost'));

        // Money is an exact decimal string, never a float.
        foreach (['stake_total', 'stake_settled', 'winnings_total', 'net_result', 'win_rate_percent'] as $field) {
            $this->assertIsString($response->json('data.totals.'.$field), "{$field} must be a decimal string.");
            $this->assertMatchesRegularExpression('/^-?\d+\.\d{2}$/', $response->json('data.totals.'.$field));
        }

        $this->assertSame('100.00', $response->json('data.totals.win_rate_percent'));

        // The continuous series adds up to the totals, whatever the bucket count.
        $series = $response->json('data.series');
        $this->assertSame(3, array_sum(array_column($series, 'bets')));
        $this->assertGreaterThanOrEqual(3, count($series));
    }

    public function test_betting_analytics_refuses_bad_input_with_422(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/me/analytics/betting?user_id=999')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        $this->getJson('/api/v1/me/analytics/betting?wallet_id=1')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        $this->getJson('/api/v1/me/analytics/betting?from=2026-02-10&to=2026-02-01')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        $this->getJson('/api/v1/me/analytics/betting?from=2024-01-01&to=2026-01-01')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        $this->getJson('/api/v1/me/analytics/betting?interval=hour')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        $this->getJson('/api/v1/me/analytics/betting?from=01-02-2026')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_grade_history_and_refresh_answer_for_a_member(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/account/grade/history?limit=5')
            ->assertOk()
            ->assertJsonStructure(['data' => ['history', 'count']]);

        $refresh = $this->postJson('/api/v1/account/grade/refresh')->assertOk();

        $this->assertIsString($refresh->json('data.grade.grade_key'));
        $this->assertNotSame('', $refresh->json('data.grade.grade_key'));
        $this->assertIsString($refresh->json('data.grade.qualifying_spend'));

        $this->getJson('/api/v1/account/grade/history?limit=0')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        $this->getJson('/api/v1/account/grade/history?user_id=1')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_a_wallet_transaction_is_readable_by_its_owner_only(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $wallet = Wallet::factory()->create(['user_id' => $alice->getKey()]);

        // Built exactly as the existing wallet-transactions list test builds its rows.
        $transaction = new FinancialTransaction();
        $transaction->forceFill([
            'user_id' => $alice->getKey(),
            'wallet_id' => $wallet->getKey(),
            'reference_number' => 'TX-GAP-SMOKE-0001',
            'type' => TransactionType::Deposit->value,
            'status' => TransactionStatus::Completed->value,
            'amount' => '75.00',
            'fee' => '0.00',
            'currency' => Currency::THB->value,
            'description' => 'Synthetic deposit',
            'processed_at' => now(),
        ])->save();

        Sanctum::actingAs($alice);

        $byReference = $this->getJson('/api/v1/wallet/transactions/TX-GAP-SMOKE-0001')->assertOk();

        // The list shape the existing endpoint already returns is preserved ...
        $this->assertSame('deposit', $byReference->json('data.transaction.type'));
        $this->assertSame('75.00', $byReference->json('data.transaction.amount'));
        // ... and the detail fields are added on top of it.
        $this->assertFalse($byReference->json('data.transaction.is_reversed'));
        $this->assertNull($byReference->json('data.transaction.reversed_at'));
        $this->assertNull($byReference->json('data.transaction.related'));

        $this->getJson('/api/v1/wallet/transactions/'.$transaction->getKey())->assertOk();
        $this->getJson('/api/v1/wallet/transactions/no-such-transaction')->assertNotFound();

        // A reversed transaction reads as reversed. The ledger writes status and
        // reversed_at together; lifecycle fields are not mass-assignable, hence forceFill.
        $reversed = new FinancialTransaction();
        $reversed->forceFill([
            'user_id' => $alice->getKey(),
            'wallet_id' => $wallet->getKey(),
            'reference_number' => 'TX-GAP-SMOKE-0002',
            'type' => TransactionType::Deposit->value,
            'status' => TransactionStatus::Reversed->value,
            'amount' => '20.00',
            'fee' => '0.00',
            'currency' => Currency::THB->value,
            'description' => 'Synthetic reversed deposit',
            'processed_at' => now(),
            'reversed_at' => now(),
        ])->save();

        $reversedResponse = $this->getJson('/api/v1/wallet/transactions/TX-GAP-SMOKE-0002')->assertOk();
        $this->assertTrue($reversedResponse->json('data.transaction.is_reversed'));
        $this->assertIsString($reversedResponse->json('data.transaction.reversed_at'));

        // The same reference and the same id are a 404 for anybody else.
        Sanctum::actingAs($bob);

        $this->getJson('/api/v1/wallet/transactions/TX-GAP-SMOKE-0001')->assertNotFound();
        $this->getJson('/api/v1/wallet/transactions/'.$transaction->getKey())->assertNotFound();
    }

    public function test_coupon_history_is_empty_for_a_new_member(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/me/coupons?per_page=500')->assertOk();

        $this->assertSame([], $response->json('data.items'));
        $this->assertSame(0, $response->json('data.pagination.total'));
        $this->assertLessThanOrEqual(50, $response->json('data.pagination.per_page'));
    }

    public function test_push_and_testimonial_endpoints_validate_and_reach_their_service_without_a_server_error(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/me/push-tokens', [])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        $this->postJson('/api/v1/me/push-tokens', ['token' => 'short', 'platform' => 'android'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        $this->postJson('/api/v1/me/push-tokens', ['token' => str_repeat('a', 32), 'platform' => 'android', 'user_id' => 1])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        $this->postJson('/api/v1/me/push-tokens/revoke', [])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        $this->postJson('/api/v1/me/testimonials', [])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        $this->postJson('/api/v1/me/testimonials', ['quote' => 'too short', 'rating' => 5])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
        $this->postJson('/api/v1/me/testimonials', ['quote' => str_repeat('x', 40), 'rating' => 9])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');

        // The happy paths depend on feature flags and policy owned by the
        // services, so the accepted outcomes differ per environment. What must
        // never happen is a 500: that is a wrong argument name or return type.
        $responses = [
            'push register' => $this->postJson('/api/v1/me/push-tokens', ['token' => str_repeat('a', 32), 'platform' => 'android', 'provider' => 'fcm']),
            'push revoke' => $this->postJson('/api/v1/me/push-tokens/revoke', ['token' => str_repeat('a', 32)]),
            'testimonial' => $this->postJson('/api/v1/me/testimonials', ['quote' => 'A synthetic testimonial that is long enough.', 'rating' => 5]),
        ];

        foreach ($responses as $label => $response) {
            $this->assertLessThan(500, $response->getStatusCode(), "{$label} answered with a server error.");
        }
    }

    public function test_can_reply_tells_the_truth_for_a_resolved_case(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $reference = (string) $this->postJson('/api/v1/me/support/cases', [
            'category' => 'payment',
            'priority' => 'normal',
            'subject' => 'Synthetic payment support case',
            'body' => 'Synthetic test body; no production payment is implied.',
        ])->assertCreated()->json('data.case.reference');

        SupportCase::query()
            ->where('public_reference', $reference)
            ->firstOrFail()
            ->forceFill(['status' => 'resolved'])
            ->save();

        $canReply = $this->getJson('/api/v1/me/support/cases/'.$reference)
            ->assertOk()
            ->json('data.case.can_reply');

        $this->assertIsBool($canReply);

        $reply = $this->postJson('/api/v1/me/support/cases/'.$reference.'/reply', [
            'body' => 'Synthetic reply on a resolved case.',
        ]);

        // can_reply is a promise to the app: true means a reply is accepted,
        // false means it is refused with 409. Anything else means the rule in
        // SupportCaseResource::NOT_REPLYABLE and the service disagree.
        $this->assertSame(
            $canReply ? 201 : 409,
            $reply->getStatusCode(),
            'can_reply said '.json_encode($canReply).' for a resolved case but the reply answered '
            .$reply->getStatusCode().'. Align SupportCaseResource::NOT_REPLYABLE with SupportCaseService.',
        );
    }

    public function test_coupon_redeem_is_refused_while_the_real_money_switch_is_closed(): void
    {
        $member = $this->makeEligiblePlayer(User::factory()->create());

        Sanctum::actingAs($member);
        config(['real_money.enabled' => false, 'conversion_tooling.coupons.enabled' => true]);

        // The switch is asked before any lookup, so the code need not exist.
        $this->postJson('/api/v1/me/coupons/redeem', ['code' => 'NO-SUCH-COUPON'])
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'real_money_disabled');

        $this->assertDatabaseCount('promo_coupon_redemptions', 0);
    }

    public function test_coupon_redeem_answers_an_unknown_code_with_404_and_a_message_authored_by_the_controller(): void
    {
        $member = $this->makeEligiblePlayer(User::factory()->create());

        Sanctum::actingAs($member);
        config(['real_money.enabled' => true, 'conversion_tooling.coupons.enabled' => true]);

        $response = $this->postJson('/api/v1/me/coupons/redeem', ['code' => 'NO-SUCH-COUPON'])
            ->assertStatus(404)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'coupon_not_found');

        $this->assertSame('Coupon not found.', $response->json('error.message'));
        $this->assertDatabaseCount('promo_coupon_redemptions', 0);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function couponRefusals(): array
    {
        return [
            'expired' => [['expires_at' => '-1 minute'], 'coupon_expired', 'This coupon has expired.'],
            'inactive' => [['is_active' => false], 'coupon_inactive', 'This coupon is not active.'],
            'not started' => [['starts_at' => '+1 day'], 'coupon_not_started', 'This coupon is not active yet.'],
            'exhausted' => [['max_redemptions' => 1, 'redemptions_count' => 1], 'coupon_exhausted', 'This coupon has no redemptions left.'],
            'minimum deposit' => [['min_deposit_total' => '100.00'], 'coupon_minimum_deposit_unmet', 'A qualifying deposit is required for this coupon.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('couponRefusals')]
    public function test_coupon_redeem_refuses_each_known_state_with_its_stable_code_and_a_fixed_message(array $state, string $code, string $message): void
    {
        $member = $this->makeEligiblePlayer(User::factory()->create());

        Sanctum::actingAs($member);
        config(['real_money.enabled' => true, 'conversion_tooling.coupons.enabled' => true]);

        foreach (['expires_at', 'starts_at'] as $moment) {
            if (isset($state[$moment])) {
                $state[$moment] = now()->modify((string) $state[$moment]);
            }
        }

        PromoCoupon::query()->create(array_merge([
            'code' => 'GAPSMOKE-REFUSAL',
            'title' => 'Gap smoke refusal',
            'amount' => '50.00',
        ], $state));

        $response = $this->postJson('/api/v1/me/coupons/redeem', ['code' => 'gapsmoke-refusal'])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', $code);

        // The sentence is the API's own, never the exception's.
        $this->assertSame($message, $response->json('error.message'));

        if ($code === 'coupon_minimum_deposit_unmet') {
            $response->assertJsonPath('error.details.required', '100.00')
                ->assertJsonPath('error.details.currency', 'THB');
        }

        $this->assertDatabaseCount('promo_coupon_redemptions', 0);
    }

    public function test_coupon_redeem_credits_the_wallet_once_and_refuses_a_second_redemption(): void
    {
        $member = $this->makeEligiblePlayer(User::factory()->create());

        Sanctum::actingAs($member);
        config(['real_money.enabled' => true, 'conversion_tooling.coupons.enabled' => true]);

        PromoCoupon::query()->create([
            'code' => 'GAPSMOKE50',
            'title' => 'Gap smoke welcome',
            'amount' => '50.00',
            'currency' => 'THB',
            'target_wallet_type' => 'bonus',
            'per_user_limit' => 1,
            'max_redemptions' => 10,
        ]);

        $first = $this->postJson('/api/v1/me/coupons/redeem', ['code' => ' gapsmoke50 '])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.redemption.coupon_code', 'GAPSMOKE50')
            ->assertJsonPath('data.redemption.granted_amount', '50.00')
            ->assertJsonPath('data.redemption.currency', 'THB');

        $this->assertNotNull($first->json('data.redemption.id'));
        $this->assertDatabaseCount('promo_coupon_redemptions', 1);
        $this->assertSame(1, (int) PromoCoupon::query()->where('code', 'GAPSMOKE50')->value('redemptions_count'));

        $bonus = app(WalletService::class)->getOrCreateWallet($member, Currency::THB, WalletType::Bonus);
        $this->assertSame(0, bccomp((string) $bonus->refresh()->balance, '50.00', 2), 'the bonus wallet must hold exactly the granted 50.00');

        // The history endpoint now shows it, newest first.
        $this->getJson('/api/v1/me/coupons')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.coupon_code', 'GAPSMOKE50');

        // per_user_limit is 1: the second attempt is refused and nothing more is credited.
        $this->postJson('/api/v1/me/coupons/redeem', ['code' => 'GAPSMOKE50'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'coupon_already_redeemed');

        $this->assertDatabaseCount('promo_coupon_redemptions', 1);
        $this->assertSame(0, bccomp((string) $bonus->refresh()->balance, '50.00', 2));
    }

    public function test_coupon_redeem_sits_behind_the_age_and_legal_consent_middleware(): void
    {
        // A member with no age attestation: refused before the controller runs.
        Sanctum::actingAs(User::factory()->create());
        config(['real_money.enabled' => true]);

        $this->postJson('/api/v1/me/coupons/redeem', ['code' => 'NO-SUCH-COUPON'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'age_attestation_required');

        $this->assertDatabaseCount('promo_coupon_redemptions', 0);
    }

    public function test_every_new_endpoint_refuses_an_anonymous_caller(): void
    {
        $this->getJson('/api/v1/account/grade/history')->assertUnauthorized();
        $this->postJson('/api/v1/account/grade/refresh')->assertUnauthorized();
        $this->getJson('/api/v1/wallet/transactions/anything')->assertUnauthorized();
        $this->getJson('/api/v1/me/analytics/betting')->assertUnauthorized();
        $this->getJson('/api/v1/me/support/cases')->assertUnauthorized();
        $this->postJson('/api/v1/me/support/cases', [])->assertUnauthorized();
        $this->getJson('/api/v1/me/support/cases/ABC-123')->assertUnauthorized();
        $this->postJson('/api/v1/me/support/cases/ABC-123/reply', [])->assertUnauthorized();
        $this->postJson('/api/v1/me/push-tokens', [])->assertUnauthorized();
        $this->postJson('/api/v1/me/push-tokens/revoke', [])->assertUnauthorized();
        $this->getJson('/api/v1/me/coupons')->assertUnauthorized();
        $this->postJson('/api/v1/me/coupons/redeem', [])->assertUnauthorized();
        $this->postJson('/api/v1/me/testimonials', [])->assertUnauthorized();
    }
}
