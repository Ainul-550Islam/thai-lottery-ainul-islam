<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\EnforceRealMoneyLicense;
use App\Http\Middleware\GuardRealMoneyRoutes;
use App\Services\License\LicenseService;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The licence gate on the real-money routes, exercised with the real LicenseService, the real middleware classes and
 * real framework Request / Route objects. The only thing replaced is the application container (a bare one that holds
 * the config the middleware reads).
 */
final class GuardRealMoneyRoutesTest extends TestCase
{
    private Repository $config;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config = new Repository([
            'payment' => ['country' => 'TH'],
            'real_money' => [
                'enabled' => true,
                'license' => $this->validLicense(),
                'authorized_countries' => ['TH', 'BD'],
                'guarded_routes' => ['api.v1.deposits.store', 'player.deposit.store'],
            ],
        ]);

        $container = new Container();
        $container->instance('config', $this->config);
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function validLicense(): array
    {
        return [
            'issuer' => 'Example Licensing Authority',
            'scope' => 'thai-lottery-betting',
            'expiry' => date('Y-m-d', strtotime('+1 year')),
            'countries' => 'TH,BD',
            'signature' => 'abc123',
        ];
    }

    private function middleware(): GuardRealMoneyRoutes
    {
        return new GuardRealMoneyRoutes(
            new EnforceRealMoneyLicense(new LicenseService((array) $this->config->get('real_money'))),
            $this->config,
        );
    }

    private function request(?string $routeName, string $uri = 'api/v1/deposits'): Request
    {
        $route = new Route('POST', $uri, static fn () => null);

        if ($routeName !== null) {
            $route->name($routeName);
        }

        $request = Request::create('/'.$uri, 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
        $request->setRouteResolver(static fn () => $route);

        return $request;
    }

    /** Runs the guard and reports whether the downstream handler (the rest of the stack) was reached. */
    private function callGuard(?string $routeName, ?SymfonyResponse $downstream = null): array
    {
        $reached = false;
        $response = $this->middleware()->handle(
            $this->request($routeName),
            function () use (&$reached, $downstream): SymfonyResponse {
                $reached = true;

                return $downstream ?? new JsonResponse(['ok' => true]);
            },
        );

        return [$response, $reached];
    }

    /** @return array<string, mixed> */
    private function payload(SymfonyResponse $response): array
    {
        return (array) json_decode((string) $response->getContent(), true);
    }

    public function test_a_route_that_is_not_listed_is_never_touched_even_without_a_licence(): void
    {
        $this->config->set('real_money.license', []);

        [$response, $reached] = $this->callGuard('api.v1.bets.cancel');

        $this->assertTrue($reached);
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_a_route_without_a_name_passes_through(): void
    {
        $this->config->set('real_money.license', []);

        [, $reached] = $this->callGuard(null);

        $this->assertTrue($reached);
    }

    public function test_while_the_master_switch_is_closed_the_licence_gate_stays_out_of_the_way(): void
    {
        $this->config->set('real_money.license', []);

        foreach ([false, null, 'true', 1, '1'] as $closed) {
            $this->config->set('real_money.enabled', $closed);

            [, $reached] = $this->callGuard('api.v1.deposits.store');

            $this->assertTrue($reached, 'only a strict boolean true opens the gate; got '.var_export($closed, true));
        }
    }

    public function test_an_open_switch_with_no_licence_is_refused_with_403_and_a_stable_code(): void
    {
        $this->config->set('real_money.license', []);

        [$response, $reached] = $this->callGuard('api.v1.deposits.store');

        $this->assertFalse($reached, 'the request must not reach auth, the controller or any money service');
        $this->assertSame(403, $response->getStatusCode());
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame('REAL_MONEY_NOT_LICENSED', $this->payload($response)['status']);
        $this->assertSame('real_money.license.issuer_missing', $this->payload($response)['code']);
    }

    public function test_every_licence_field_is_required(): void
    {
        foreach (['issuer', 'scope', 'expiry', 'countries', 'signature'] as $field) {
            $license = $this->validLicense();
            unset($license[$field]);
            $this->config->set('real_money.license', $license);

            [$response, $reached] = $this->callGuard('api.v1.deposits.store');

            $this->assertFalse($reached, $field.' missing must refuse');
            $this->assertSame(403, $response->getStatusCode(), $field);
            $this->assertSame('real_money.license.'.$field.'_missing', $this->payload($response)['code'], $field);
        }
    }

    public function test_an_expired_licence_is_refused(): void
    {
        $license = $this->validLicense();
        $license['expiry'] = date('Y-m-d', strtotime('-1 day'));
        $this->config->set('real_money.license', $license);

        [$response, $reached] = $this->callGuard('player.deposit.store');

        $this->assertFalse($reached);
        $this->assertSame('real_money.license.expired', $this->payload($response)['code']);
    }

    public function test_a_licence_that_does_not_cover_the_deployments_market_is_refused(): void
    {
        // The licence is complete and valid, but only for Bangladesh; this deployment serves Thailand.
        $this->config->set('real_money.authorized_countries', ['BD']);
        $this->config->set('payment.country', 'TH');

        [$response, $reached] = $this->callGuard('api.v1.deposits.store');

        $this->assertFalse($reached);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('real_money.license.country_not_authorized', $this->payload($response)['code']);
    }

    public function test_the_market_comparison_is_case_insensitive(): void
    {
        $this->config->set('payment.country', 'th');

        [, $reached] = $this->callGuard('api.v1.deposits.store');

        $this->assertTrue($reached);
    }

    public function test_a_complete_licence_lets_the_request_through_and_returns_the_downstream_response_untouched(): void
    {
        [$response, $reached] = $this->callGuard('api.v1.deposits.store');

        $this->assertTrue($reached);
        $this->assertSame(['ok' => true], $this->payload($response));
    }

    public function test_downstream_responses_of_every_kind_are_returned_without_a_type_error(): void
    {
        // Regression: the middleware used to declare Illuminate\Http\Response|JsonResponse, so a licensed web form that
        // answered with a redirect (every deposit / withdrawal / bet form does) died with a TypeError.
        $responses = [
            'redirect' => new RedirectResponse('/deposit/status/1'),
            'plain' => new Response('ok', 200),
            'json' => new JsonResponse(['ok' => true], 201),
            'symfony' => new SymfonyResponse('', 204),
        ];

        foreach ($responses as $label => $downstream) {
            [$response, $reached] = $this->callGuard('player.deposit.store', $downstream);

            $this->assertTrue($reached, $label);
            $this->assertSame($downstream, $response, $label);
        }
    }

    public function test_the_gate_does_not_depend_on_who_is_calling(): void
    {
        $this->config->set('real_money.license', []);

        // No user, no guard, no token: still refused (a gate that waited for authentication would fail open for
        // a bearer-token request, because group middleware runs before auth).
        $request = $this->request('api.v1.deposits.store');
        $request->setUserResolver(static fn () => null);

        $response = $this->middleware()->handle($request, static fn () => new JsonResponse(['ok' => true]));

        $this->assertSame(403, $response->getStatusCode());
    }

    public function test_garbage_in_the_guarded_list_is_ignored_not_trusted(): void
    {
        $this->config->set('real_money.guarded_routes', ['', null, 42, ['x'], 'api.v1.deposits.store']);
        $this->config->set('real_money.license', []);

        [, $guardedReached] = $this->callGuard('api.v1.deposits.store');
        [, $otherReached] = $this->callGuard('api.v1.bets.cancel');

        $this->assertFalse($guardedReached);
        $this->assertTrue($otherReached);
    }

    public function test_a_missing_or_empty_guarded_list_guards_nothing(): void
    {
        $this->config->set('real_money.license', []);

        foreach ([[], null] as $list) {
            $this->config->set('real_money.guarded_routes', $list);

            [, $reached] = $this->callGuard('api.v1.deposits.store');

            $this->assertTrue($reached, var_export($list, true));
        }
    }

    public function test_a_single_name_where_a_list_was_expected_still_guards_that_route(): void
    {
        // A misconfiguration must fail CLOSED: reading "api.v1.deposits.store" as a one-element list guards it,
        // ignoring it would silently guard nothing.
        $this->config->set('real_money.guarded_routes', 'api.v1.deposits.store');
        $this->config->set('real_money.license', []);

        [, $reached] = $this->callGuard('api.v1.deposits.store');

        $this->assertFalse($reached);
    }
}
