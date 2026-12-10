<?php

declare(strict_types=1);

namespace Tests\Feature\RealMoney;

use App\Http\Middleware\GuardRealMoneyRoutes;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * Keeps the real-money licence gate honest as the route table changes. It reads the application's REAL route table;
 * no request is made and no database is touched.
 *
 * The gate is name-based (config('real_money.guarded_routes')), so two things can silently rot:
 *   - a name in the list stops matching a route (the route is renamed or removed) and guards nothing;
 *   - a new money route is added and nobody puts it in the list.
 * Both fail here, with the offending names in the message.
 */
final class RealMoneyGuardedRoutesTest extends TestCase
{
    /**
     * Regulated routes (a POST behind both `adult` and `legal.current`) that are deliberately NOT behind the licence
     * gate, with the reason. To guard one, add its name to real_money.guarded_routes and delete it from this list.
     *
     * @var array<string, string>
     */
    private const ALLOWED_UNGUARDED = [
        'api.v1.bets.cancel' => 'cancelling returns the stake to the player; blocking it would trap their money',
        'api.v1.glo.claims.cancel' => 'withdraws a prize claim the player filed; moves no money',
        'api.v1.glo.claims.store' => 'files a claim for a prize already won; paying it is a separate, permission-gated staff step',
        'api.v1.me.coupons.redeem' => 'redeems a promotional coupon; the controller already fails closed on RealMoneyGate (coupon_redemption). Same open question as member.rewards.coupons.redeem: decide with compliance whether promotional credit needs the licence gate',
        'api.v1.payments.intents.cancel' => 'cancels a pending payment intent; moves no money',
        'api.v1.payouts.cancel' => 'cancels a pending payout request; the money stays with the player',
        'api.v1.player.dashboard.wagers.cancel' => 'wager cancellation returns the stake',
        'api.v1.player.history.cancel' => 'slip cancellation returns the stake',
        'api.v1.player.profile.bank' => "stores the player's payout bank account; moves no money",
        'api.v1.player.profile.transfer' => "Cash <-> Win transfer between the player's own pockets",
        'api.v1.prize-claims.store' => 'files a claim for a prize already won',
        'api.v1.wallet.conversions.quote' => 'quote only',
        'api.v1.wallet.conversions.reverse' => "reverses a conversion between the player's own wallets",
        'api.v1.wallet.conversions.store' => "conversion between the player's own wallets",
        'api.v1.wallet.transfers.store' => "Cash <-> Win transfer between the player's own pockets (API twin of player.transfer.store)",
        'api.v1.withdrawals.cancel' => 'cancelling releases the held amount back to the wallet',
        'member.rewards.coupons.redeem' => 'redeems a promotional coupon; decide with compliance whether promotional credit needs the gate',
        'member.rewards.loyalty.redeem' => 'redeems loyalty points; same question as coupons',
        'player.transfer.store' => "Cash <-> Win transfer between the player's own pockets",
        'player.wallet.conversion.store' => "conversion between the player's own wallets",
    ];

    /**
     * @return list<Route>
     */
    private function routes(): array
    {
        return array_values(RouteFacade::getRoutes()->getRoutes());
    }

    public function test_every_name_in_the_guarded_list_is_a_real_route(): void
    {
        $existing = [];

        foreach ($this->routes() as $route) {
            if (is_string($route->getName()) && $route->getName() !== '') {
                $existing[$route->getName()] = true;
            }
        }

        $guarded = (array) config('real_money.guarded_routes');

        $this->assertNotSame([], $guarded, 'the licence gate must guard something');

        $dead = array_values(array_filter($guarded, static fn ($name): bool => ! is_string($name) || ! isset($existing[$name])));

        $this->assertSame([], $dead, 'these guarded_routes names match no route, so they guard nothing: '.implode(', ', array_map('strval', $dead)));
    }

    public function test_every_regulated_route_is_guarded_or_explicitly_allowed(): void
    {
        $guarded = array_flip(array_map('strval', (array) config('real_money.guarded_routes')));
        $unaccounted = [];
        $regulatedAllowed = [];

        foreach ($this->routes() as $route) {
            $middleware = array_values(array_filter($route->middleware(), 'is_string'));

            if (! in_array('POST', $route->methods(), true)
                || ! in_array('adult', $middleware, true)
                || ! in_array('legal.current', $middleware, true)) {
                continue;
            }

            $name = (string) $route->getName();

            if ($name === '') {
                $unaccounted[] = '(unnamed) POST '.$route->uri();

                continue;
            }

            if (isset($guarded[$name])) {
                continue;
            }

            if (array_key_exists($name, self::ALLOWED_UNGUARDED)) {
                $regulatedAllowed[$name] = true;

                continue;
            }

            $unaccounted[] = $name;
        }

        $this->assertSame(
            [],
            $unaccounted,
            "These regulated routes (POST behind adult + legal.current) are neither in real_money.guarded_routes nor in ALLOWED_UNGUARDED:\n  ".implode("\n  ", $unaccounted),
        );

        // The allowlist cannot rot: every entry must still be a regulated route, and none may also be guarded.
        foreach (self::ALLOWED_UNGUARDED as $name => $reason) {
            $this->assertArrayHasKey($name, $regulatedAllowed, "ALLOWED_UNGUARDED lists [$name], which is no longer a regulated route (renamed or removed?).");
            $this->assertArrayNotHasKey($name, $guarded, "[$name] is both guarded and allowed-unguarded.");
        }
    }

    public function test_the_guard_is_mounted_in_the_web_and_api_middleware_groups(): void
    {
        $groups = $this->app['router']->getMiddlewareGroups();

        foreach (['web', 'api'] as $group) {
            $this->assertContains(
                GuardRealMoneyRoutes::class,
                $groups[$group] ?? [],
                "GuardRealMoneyRoutes is not in the [$group] middleware group: add it in bootstrap/app.php (appendToGroup).",
            );
        }
    }
}
