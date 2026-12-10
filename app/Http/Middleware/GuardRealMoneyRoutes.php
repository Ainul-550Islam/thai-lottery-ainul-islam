<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the real-money licence gate (EnforceRealMoneyLicense) to the routes named in
 * config('real_money.guarded_routes').
 *
 * WHY THIS EXISTS
 * config/real_money.php has always said that real-money routes answer 403 REAL_MONEY_NOT_LICENSED unless the
 * licence is complete, and has always carried a `guarded_routes` list. Nothing read that list and the licence
 * middleware was attached to no route, so the only thing standing between a player and real money was the
 * REAL_MONEY_ENABLED switch. Four of the eight names in the list also did not exist (api.deposit.store,
 * api.withdrawal.store, api.bet.store, api.bulk-bet.store), so even a wired gate would have guarded half of what
 * it claimed to.
 *
 * HOW IT IS MOUNTED
 * bootstrap/app.php appends it to the `web` and `api` middleware groups. It is route middleware, so it runs
 * after routing and can read the matched route's NAME; the list in config is therefore the single place that
 * says which routes are real-money routes. tests/Feature/RealMoney/RealMoneyGuardedRoutesTest fails when a name
 * in the list does not exist, or when a regulated route (adult + legal.current POST) is neither guarded nor
 * explicitly allowed.
 *
 * WHEN IT ACTS
 *  - route not in the list            -> passes through untouched
 *  - REAL_MONEY_ENABLED not exactly true -> passes through untouched: the master switch is closed, so every money
 *                                        service already refuses through RealMoneyGate with its own codes, and
 *                                        this gate must not change what those refusals look like
 *  - switch open                      -> the licence must be complete, unsigned-free, unexpired and cover the
 *                                        deployment's market, otherwise 403 REAL_MONEY_NOT_LICENSED
 *
 * It is deliberately independent of authentication: group middleware runs before `auth`, and a gate that waited
 * for the user would have to fail OPEN for an unauthenticated or bearer-token request. A guarded route with no
 * valid licence therefore answers 403 even to an anonymous caller, which discloses nothing but the deployment's
 * licence state.
 */
final class GuardRealMoneyRoutes
{
    public function __construct(
        private readonly EnforceRealMoneyLicense $license,
        private readonly Repository $config,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->route()?->getName();

        if (! is_string($name) || $name === '' || ! in_array($name, $this->guardedRoutes(), true)) {
            return $next($request);
        }

        if ($this->config->get('real_money.enabled', false) !== true) {
            return $next($request);
        }

        return $this->license->handle($request, $next);
    }

    /**
     * @return list<string>
     */
    private function guardedRoutes(): array
    {
        $names = [];

        foreach ((array) $this->config->get('real_money.guarded_routes', []) as $name) {
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }
}
