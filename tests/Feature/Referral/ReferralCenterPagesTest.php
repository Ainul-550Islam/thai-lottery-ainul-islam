<?php

declare(strict_types=1);

namespace Tests\Feature\Referral;

use App\Enums\CommissionStatus;
use App\Enums\Currency;
use App\Enums\FinancialTransactionType;
use App\Enums\WalletType;
use App\Models\Agent;
use App\Models\AgentCommission;
use App\Models\Bet;
use App\Models\User;
use App\Services\Affiliate\ReferralCenterPageQuery;
use App\Services\Affiliate\ReferralCenterPageService;
use App\Services\Affiliate\ReferralCenterService;
use App\Services\Agent\AgentReferralService;
use App\Services\Agent\PublicReferralLinkService;
use App\Services\Finance\Money;
use App\Services\Finance\WalletService;
use Database\Seeders\LedgerAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Referral & Affiliate Center pages draw real data through ReferralCenterPageService, which sits on top of the
 * ReferralCenterService that the JSON API and the dashboard summary already use. Nothing on a page is a fixture.
 */
final class ReferralCenterPagesTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const PATHS = ['/referral', '/referral/link', '/referral/qr', '/referral/statistics', '/referral/users', '/referral/commission', '/referral/earnings'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RolePermissionSeeder::class, LedgerAccountSeeder::class]);
        config([
            'finance.withdrawal.min' => '1000.00',
            'finance.withdrawal.max' => '40000.00',
            'payment.withdrawal.enabled' => true,
            'real_money.enabled' => true,
            'rewards.referral.active_window_days' => 30,
            'referral_center.per_page' => 10,
        ]);
    }

    /**
     * One agent (6.5% = the fraction 0.0650) who referred one player and earned one paid 65.00 commission from them.
     *
     * @return array{owner: User, agent: Agent, referred: User}
     */
    private function fixture(): array
    {
        $owner = User::factory()->create(['username' => 'captainthai']);
        $agent = Agent::factory()->active()->create([
            'user_id' => $owner->getKey(),
            'agent_code' => 'THAI777',
            'commission_rate' => '0.0650',
            'total_commission_earned' => '65.00',
            'total_commission_paid' => '65.00',
        ]);

        $referred = User::factory()->create(['username' => 'playeralpha99']);
        app(AgentReferralService::class)->attributeUser($referred, 'THAI777');

        $bet = Bet::factory()->lost()->create([
            'user_id' => $referred->getKey(),
            'stake_amount' => '1000.00',
            'currency' => Currency::THB,
        ]);

        AgentCommission::query()->create([
            'reference_number' => 'COM-PAGES-0001',
            'agent_id' => $agent->getKey(),
            'user_id' => $referred->getKey(),
            'bet_id' => $bet->getKey(),
            'draw_id' => $bet->draw_id,
            'currency' => Currency::THB,
            'base_amount' => '1000.00',
            'commission_rate' => '0.0650',
            'commission_amount' => '65.00',
            'status' => CommissionStatus::Paid,
            'accrued_at' => now(),
            'paid_at' => now(),
        ]);

        return ['owner' => $owner, 'agent' => $agent, 'referred' => $referred];
    }

    private function creditCommissionWallet(User $member, string $amount, string $key): void
    {
        $wallets = app(WalletService::class);
        $wallet = $wallets->getOrCreateWallet($member, Currency::THB, WalletType::Commission);
        $wallets->credit($wallet, Money::of($amount, Currency::THB), FinancialTransactionType::Commission, $key);
    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        foreach (self::PATHS as $path) {
            $this->get($path)->assertRedirect();
        }
    }

    public function test_the_routes_carry_the_names_the_pages_link_to(): void
    {
        $expected = [
            'player.referral' => '/referral',
            'player.referral.link' => '/referral/link',
            'player.referral.qr' => '/referral/qr',
            'player.referral.statistics' => '/referral/statistics',
            'player.referral.users' => '/referral/users',
            'player.referral.commission' => '/referral/commission',
            'player.referral.earnings' => '/referral/earnings',
        ];

        foreach ($expected as $name => $path) {
            $this->assertSame($path, route($name, [], false), $name);
        }
    }

    public function test_the_pages_sit_behind_the_same_guards_as_the_read_api(): void
    {
        // GET /api/v1/me/referral-center is served behind auth:sanctum + active + throttle:api. The pages show the same
        // read model, so a suspended account is refused and every page is rate limited.
        foreach (['player.referral', 'player.referral.link', 'player.referral.qr', 'player.referral.statistics', 'player.referral.users', 'player.referral.commission', 'player.referral.earnings'] as $name) {
            $middleware = array_values(array_filter(app('router')->getRoutes()->getByName($name)->gatherMiddleware(), 'is_string'));

            foreach (['auth', 'active', 'throttle:api'] as $required) {
                $this->assertContains($required, $middleware, $name.' lost '.$required);
            }
        }
    }

    public function test_every_page_opens_for_the_member_and_shows_their_real_figures(): void
    {
        $f = $this->fixture();
        $url = app(PublicReferralLinkService::class)->publicUrlFor($f['agent']);

        $this->actingAs($f['owner'])->get('/referral')->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Referral &amp; Affiliate Center', false)
            ->assertSee($url, false)
            ->assertSee('65.00')
            ->assertSee('pl***99');

        $this->actingAs($f['owner'])->get('/referral/link')->assertOk()
            ->assertSee('THAI777')
            ->assertSee($url, false);

        $this->actingAs($f['owner'])->get('/referral/qr')->assertOk()
            ->assertSee($url, false);

        $this->actingAs($f['owner'])->get('/referral/statistics')->assertOk()
            ->assertSee('Referral Statistics');

        $this->actingAs($f['owner'])->get('/referral/users')->assertOk()
            ->assertSee('pl***99')
            ->assertSee('0 of 1')
            ->assertSee('Active = a bet in the last 30 days.');

        $this->actingAs($f['owner'])->get('/referral/commission')->assertOk()
            ->assertSee('6.5%')
            ->assertSee('65.00')
            ->assertSee('pl***99');

        $this->actingAs($f['owner'])->get('/referral/earnings')->assertOk()
            ->assertSee('65.00');
    }

    public function test_referred_members_are_never_shown_in_clear(): void
    {
        $f = $this->fixture();

        foreach (self::PATHS as $path) {
            $this->actingAs($f['owner'])->get($path)->assertOk()->assertDontSee('playeralpha99');
        }
    }

    public function test_the_payout_button_is_offered_only_when_the_commission_wallet_reaches_the_withdrawal_minimum(): void
    {
        $f = $this->fixture();

        // Empty commission wallet: the button is disabled and carries no request data.
        $this->actingAs($f['owner'])->get('/referral/commission')->assertOk()
            ->assertDontSee('data-rc-payout', false);

        $this->creditCommissionWallet($f['owner'], '500.00', 'seed-comm-pages-below-min');
        $this->actingAs($f['owner'])->get('/referral/commission')->assertOk()
            ->assertDontSee('data-rc-payout', false);

        $this->creditCommissionWallet($f['owner'], '1000.00', 'seed-comm-pages-at-min');
        $page = $this->actingAs($f['owner'])->get('/referral/commission')->assertOk()
            ->assertSee('data-rc-payout="/api/v1/me/referral-center/payout-requests"', false)
            ->assertSee('data-rc-amount="1500.00"', false);
        $this->assertMatchesRegularExpression(
            '/data-rc-key="[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}"/',
            (string) $page->getContent(),
        );

        // The request is capped at the withdrawal maximum, never above it.
        config(['finance.withdrawal.max' => '1200.00']);
        $this->actingAs($f['owner'])->get('/referral')->assertOk()
            ->assertSee('data-rc-amount="1200.00"', false);
    }

    public function test_the_pages_state_only_facts_the_system_proves(): void
    {
        $f = $this->fixture();
        config([
            'rewards.referral.active_window_days' => 14,
            'player_experience.support.hours' => '09:00-18:00',
            'player_experience.support.timezone' => 'Asia/Bangkok',
        ]);

        // None of the old, hand-typed promises survives on any page.
        $old = ['Unlimited Earning', 'No Limit', '24/7', 'Lifetime', 'Real-time', 'Easy payout', 'Exclusive VIP', 'VIP Partner',
            'Together We Win', 'Your Success', 'any time', 'every referral', 'Invite More, Earn More', 'start earning', 'commission trend'];
        foreach (self::PATHS as $path) {
            $response = $this->actingAs($f['owner'])->get($path)->assertOk();
            foreach ($old as $claim) {
                $response->assertDontSee($claim, false);
            }
        }

        // What the center page states comes from the system's own rules and settings.
        $this->actingAs($f['owner'])->get('/referral')->assertOk()
            ->assertSee('Active = bet in 14 days')
            ->assertSee('Support Hours')
            ->assertSee('09:00–18:00')
            ->assertSee('Payouts from')
            ->assertSee('aria-label="Referral growth for last 30 days"', false);

        // No published support window: the tile does not invent one.
        config(['player_experience.support.hours' => '']);
        $this->actingAs($f['owner'])->get('/referral')->assertOk()
            ->assertSee('Contact us')
            ->assertDontSee('Support Hours');
    }

    public function test_the_earnings_page_labels_best_and_average_in_the_unit_of_its_chart(): void
    {
        $f = $this->fixture(); // one paid commission of 65.00, earned today

        $this->actingAs($f['owner'])->get('/referral/earnings')->assertOk()
            ->assertSee('Best day')
            ->assertSee('Average per day')
            ->assertSee('2.17'); // 65.00 / 30 days

        // The 90-day chart sums blocks of 3 days: the best is a "3 days" block, the average is still per DAY (65 / 90).
        $this->actingAs($f['owner'])->get('/referral/earnings?period=90d')->assertOk()
            ->assertSee('Best 3 days')
            ->assertSee('Average per day')
            ->assertSee('0.72');

        $this->actingAs($f['owner'])->get('/referral/earnings?period=12m')->assertOk()
            ->assertSee('Best month')
            ->assertSee('Average per month')
            ->assertSee('5.42'); // 65.00 / 12 months
    }

    public function test_the_payout_button_follows_the_withdrawal_switches(): void
    {
        $f = $this->fixture();
        $this->creditCommissionWallet($f['owner'], '1500.00', 'seed-comm-pages-switches');

        $this->actingAs($f['owner'])->get('/referral/commission')->assertOk()
            ->assertSee('data-rc-payout', false);

        // The real-money gate is closed: the engine would refuse every new request, so none is offered.
        config(['real_money.enabled' => false]);
        $this->actingAs($f['owner'])->get('/referral/commission')->assertOk()
            ->assertDontSee('data-rc-payout', false)
            ->assertSee('Payouts are not available right now');

        // The gate only opens on the boolean true, never on a truthy string.
        config(['real_money.enabled' => 'true']);
        $this->actingAs($f['owner'])->get('/referral/commission')->assertOk()
            ->assertDontSee('data-rc-payout', false);

        // Withdrawals switched off in the payment config.
        config(['real_money.enabled' => true, 'payment.withdrawal.enabled' => false]);
        $this->actingAs($f['owner'])->get('/referral')->assertOk()
            ->assertDontSee('data-rc-payout', false)
            ->assertSee('Payouts are not available right now');
    }

    public function test_the_users_page_searches_inside_the_members_own_referrals_and_pages_through_them(): void
    {
        $f = $this->fixture();
        $beta = User::factory()->create(['username' => 'betaplayer77']);
        app(AgentReferralService::class)->attributeUser($beta, 'THAI777');

        $this->actingAs($f['owner'])->get('/referral/users?q=alpha')->assertOk()
            ->assertSee('pl***99')
            ->assertDontSee('be***77');

        $this->actingAs($f['owner'])->get('/referral/users?q=zzz-none')->assertOk()
            ->assertSee('No users match')
            ->assertDontSee('pl***99');

        // LIKE wildcards are dropped, not interpreted: "%" becomes an empty search (everyone of THIS member's own
        // referrals), it can never widen the match beyond them.
        $this->actingAs($f['owner'])->get('/referral/users?q=%25')->assertOk()
            ->assertSee('pl***99')
            ->assertSee('be***77');

        config(['referral_center.per_page' => 1]);
        $this->actingAs($f['owner'])->get('/referral/users')->assertOk()
            ->assertSee('Page 1 of 2')
            ->assertSee('page=2', false)
            ->assertSee('be***77')
            ->assertDontSee('pl***99');
        $this->actingAs($f['owner'])->get('/referral/users?page=2')->assertOk()
            ->assertSee('Page 2 of 2')
            ->assertSee('pl***99')
            ->assertDontSee('be***77');
        // A stale link past the last page lands on the last page instead of an empty list.
        $this->actingAs($f['owner'])->get('/referral/users?page=999')->assertOk()
            ->assertSee('Page 2 of 2')
            ->assertSee('pl***99');
    }

    public function test_stale_or_hostile_query_values_never_break_a_page(): void
    {
        $f = $this->fixture();

        $queries = [
            '?period=1y', '?period=bogus', '?period[]=7d', '?period=12m', '?page=abc', '?page=-3', '?page[]=2',
            '?q[]=a', '?q='.str_repeat('x', 500), '?agent_id=999999', '?user_id=1&owner=2',
        ];
        foreach (self::PATHS as $path) {
            foreach ($queries as $query) {
                $this->actingAs($f['owner'])->get($path.$query)->assertOk();
            }
        }
    }

    public function test_the_page_owner_is_always_the_signed_in_member(): void
    {
        $f = $this->fixture();
        $other = User::factory()->create();
        Agent::factory()->active()->create(['user_id' => $other->getKey(), 'agent_code' => 'OTHER99']);

        // A request value naming somebody else's agent changes nothing: the other member still sees their own code.
        $this->actingAs($other)->get('/referral/link?agent_id='.$f['agent']->getKey())->assertOk()
            ->assertSee('OTHER99')
            ->assertDontSee('THAI777');
        $this->actingAs($other)->get('/referral/users?agent_id='.$f['agent']->getKey())->assertOk()
            ->assertDontSee('pl***99');
        $this->actingAs($other)->get('/referral/commission')->assertOk()
            ->assertDontSee('65.00');
    }

    public function test_a_member_without_an_agent_profile_sees_empty_pages_and_no_link(): void
    {
        $this->fixture();
        $member = User::factory()->create();

        foreach (self::PATHS as $path) {
            $this->actingAs($member)->get($path)->assertOk()
                ->assertDontSee('THAI777')
                ->assertDontSee('pl***99')
                ->assertDontSee('data-rc-payout', false);
        }

        $this->actingAs($member)->get('/referral/users')->assertOk()
            ->assertSee('0 of 0')
            ->assertSee('No referred players yet.');
    }

    public function test_page_figures_come_from_the_same_owner_as_the_api(): void
    {
        $f = $this->fixture();

        $overview = app(ReferralCenterService::class)->overviewFor($f['owner']);
        $payload = app(ReferralCenterPageService::class)->payload($f['owner'], new ReferralCenterPageQuery);

        $this->assertSame($overview['stats']['total_referrals'], $payload['stats']['total']);
        $this->assertSame($overview['stats']['active_referrals'], $payload['stats']['active']);
        $this->assertSame($overview['stats']['total_clicks'], $payload['stats']['clicks']);
        $this->assertSame($overview['referral_url'], $payload['link']['url']);
        $this->assertSame($overview['referral_code'], $payload['link']['code']);
        $this->assertSame($overview['commission_rate_percent'], $payload['commission']['rate']);
        $this->assertSame($overview['stats']['lifetime_commission'], $payload['commission']['total']);
        $this->assertSame($overview['stats']['pending_commission'], $payload['commission']['pending']);

        // The 30-day earnings chart adds up to exactly what the API's 30-day series adds up to.
        $apiTotal = '0.00';
        foreach ($overview['earnings_30d'] as $day) {
            $apiTotal = bcadd($apiTotal, (string) $day['amount'], 2);
        }
        $this->assertSame($apiTotal, $payload['earnings']['total']);
        $this->assertSame('65.00', $payload['earnings']['total']);
    }

    public function test_the_earn_up_to_headline_is_a_published_band_and_never_a_literal(): void
    {
        $f = $this->fixture();
        $band = static fn (string $rate, bool $visible, bool $enabled = true): array => [
            'enabled' => $enabled, 'public_visible' => $visible, 'rate_percentage' => $rate,
            'label_key' => 'prize_discount.affiliate_band_standard', 'eligibility_key' => 'prize_discount.affiliate_eligibility_standard',
        ];

        config([
            'discounts.affiliate_display.publish' => true,
            'discounts.affiliate_display.bands' => [
                'standard' => $band('1.00', true),
                'partner' => $band('1.50', true),
                'internal_pilot' => $band('2.25', false),
                'switched_off' => $band('9.00', true, false),
            ],
        ]);
        $this->actingAs($f['owner'])->get('/referral')->assertOk()
            ->assertSee('Earn up to 1.5% commission')
            ->assertDontSee('Earn up to 35')
            ->assertDontSee('Earn up to 2.25')
            ->assertDontSee('Earn up to 9');

        // Publishing off: the page carries no number at all.
        config(['discounts.affiliate_display.publish' => false]);
        $this->actingAs($f['owner'])->get('/referral')->assertOk()
            ->assertSee('Commission on referred bets')
            ->assertDontSee('Earn up to');
    }

    public function test_the_commission_rate_is_a_percent_derived_from_the_stored_fraction(): void
    {
        $f = $this->fixture();

        $overview = app(ReferralCenterService::class)->overviewFor($f['owner']);

        // agents.commission_rate 0.0650 is 6.5%, not 0.07% and not 650%.
        $this->assertSame('6.50', $overview['commission_rate_percent']);
    }
}
