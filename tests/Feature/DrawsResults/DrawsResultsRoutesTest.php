<?php

declare(strict_types=1);

namespace Tests\Feature\DrawsResults;

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The access rules of the Draws & Results lane, asserted on the ROUTE TABLE.
 *
 * No database, no login and no request: it reads the registered routes and their
 * middleware. That is the point - "the page and its JSON are behind the same floor as
 * the digit-game results they draw on" is a security property, and the cheapest way to
 * keep it from drifting is a test that fails the moment someone removes a middleware
 * or registers a route outside the group.
 */
final class DrawsResultsRoutesTest extends TestCase
{
    private function route(string $name): LaravelRoute
    {
        $route = Route::getRoutes()->getByName($name);

        $this->assertNotNull($route, "route {$name} is not registered (is DrawsResultsServiceProvider in bootstrap/providers.php?)");

        return $route;
    }

    /**
     * @return list<string>
     */
    private function middleware(string $name): array
    {
        return array_map('strval', $this->route($name)->gatherMiddleware());
    }

    public function test_every_route_of_the_lane_is_registered_with_the_expected_uri(): void
    {
        $this->assertSame('draws-results', $this->route('player.draws-results')->uri());
        $this->assertSame('draws-results/state', $this->route('player.draws-results.state')->uri());
        $this->assertSame('draws-results/history', $this->route('player.draws-results.history')->uri());
        $this->assertSame('draws-results/history/data', $this->route('player.draws-results.history.data')->uri());
        $this->assertSame('draws-results/games/{game}/{draw}', $this->route('player.draws-results.game-draw')->uri());
        $this->assertSame('api/v1/draws-results', $this->route('api.v1.draws-results.index')->uri());
        $this->assertSame('api/v1/draws-results/history', $this->route('api.v1.draws-results.history')->uri());
    }

    public function test_the_player_pages_sit_behind_the_same_floor_as_the_existing_draws_page(): void
    {
        foreach (['player.draws-results', 'player.draws-results.state', 'player.draws-results.history', 'player.draws-results.history.data', 'player.draws-results.game-draw'] as $name) {
            $middleware = $this->middleware($name);

            $this->assertContains('web', $middleware, "{$name}: web");
            $this->assertContains('auth', $middleware, "{$name}: auth");
            $this->assertContains('auth.session', $middleware, "{$name}: auth.session");
        }

        // and nothing weaker than the page it replaces
        $existing = array_map('strval', $this->route('player.draws')->gatherMiddleware());
        $this->assertContains('auth', $existing);
        $this->assertContains('auth.session', $existing);
    }

    public function test_the_json_endpoints_are_rate_limited(): void
    {
        foreach (['player.draws-results.state', 'player.draws-results.history.data', 'api.v1.draws-results.index', 'api.v1.draws-results.history'] as $name) {
            $this->assertContains('throttle:draws-results', $this->middleware($name), $name);
        }
    }

    public function test_the_token_api_has_the_same_floor_as_the_digit_game_results_it_draws_on(): void
    {
        foreach (['api.v1.draws-results.index', 'api.v1.draws-results.history'] as $name) {
            $middleware = $this->middleware($name);

            $this->assertContains('auth:sanctum', $middleware, $name);
            $this->assertContains('active', $middleware, $name);
        }
    }

    public function test_the_game_draw_route_only_accepts_the_two_digit_games_and_a_plain_draw_number(): void
    {
        $route = $this->route('player.draws-results.game-draw');

        $this->assertSame('s88|lao', $route->wheres['game'] ?? null);
        $this->assertSame('[A-Za-z0-9._-]{1,64}', $route->wheres['draw'] ?? null);

        $this->assertSame(1, preg_match('#^(?:'.$route->wheres['game'].')$#', 's88'));
        $this->assertSame(0, preg_match('#^(?:'.$route->wheres['game'].')$#', 'speed_88'), 'a game code is not a page key');
        $this->assertSame(0, preg_match('#^(?:'.$route->wheres['game'].')$#', 'glo'));
        $this->assertSame(1, preg_match('#^(?:'.$route->wheres['draw'].')$#', 'SPEED88-20261124-1502'));
        $this->assertSame(0, preg_match('#^(?:'.$route->wheres['draw'].')$#', '../../etc/passwd'));
        $this->assertSame(0, preg_match('#^(?:'.$route->wheres['draw'].')$#', 'a b'));
        $this->assertSame(0, preg_match('#^(?:'.$route->wheres['draw'].')$#', str_repeat('A', 65)));
    }

    public function test_the_new_pages_do_not_collide_with_the_existing_draw_routes(): void
    {
        // /draws/{id} must still resolve to the existing detail page, and /draws-results/* must be ours.
        $this->assertSame('draws/{id}', $this->route('player.draws.detail')->uri());

        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'draws-results')) {
                $this->assertNotSame('draws/{id}', $route->uri());
            }
        }
    }

    public function test_no_route_of_the_lane_is_a_write(): void
    {
        foreach (['player.draws-results', 'player.draws-results.state', 'player.draws-results.history', 'player.draws-results.history.data', 'player.draws-results.game-draw', 'api.v1.draws-results.index', 'api.v1.draws-results.history'] as $name) {
            $this->assertSame(['GET', 'HEAD'], $this->route($name)->methods(), $name.' must be read-only');
        }
    }
}
