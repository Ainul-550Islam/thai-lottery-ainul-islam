<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\RealMoneyNotLicensedException;
use App\Services\License\LicenseService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware: block real-money routes when the licence gate is not satisfied.
 *
 * Fail-closed: if the licence is incomplete, expired, unsigned, or does not cover the deployment's market, the
 * request receives 403 with a structured JSON error (API) or a redirect with a flash error (browser).
 *
 * This class is mounted by GuardRealMoneyRoutes, which decides WHICH routes it applies to from
 * config('real_money.guarded_routes'). It can also be attached to a single route directly as `real_money.license`.
 *
 * TWO DEFECTS FIXED WHEN THE GATE WAS FIRST WIRED TO ROUTES (it had been attached to none)
 *  1. The declared return type was Illuminate\Http\Response|JsonResponse. A licensed web request whose controller
 *     answers with a redirect (every deposit / withdrawal / bet form does) would have thrown a TypeError, and so
 *     would the browser refusal below (back() is a RedirectResponse). The return type is the framework's
 *     Symfony Response, which every one of those is.
 *  2. assertLicensed() was called without a country, so the licence's authorised-countries list was never
 *     compared with anything. It now receives the deployment's market (payment.country), so a licence that covers
 *     only other countries no longer opens this one.
 */
final class EnforceRealMoneyLicense
{
    public function __construct(
        private readonly LicenseService $license,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $this->license->assertLicensed($this->siteCountry());
        } catch (RealMoneyNotLicensedException $e) {
            return $this->refused($request, $e);
        }

        return $next($request);
    }

    /**
     * The market this deployment serves. Null (no country check) only when payment.country is absent from the
     * configuration; config/payment.php ships it with a default, so in practice the check always runs.
     */
    private function siteCountry(): ?string
    {
        $country = strtoupper(trim((string) config('payment.country', '')));

        return $country === '' ? null : $country;
    }

    private function refused(Request $request, RealMoneyNotLicensedException $e): Response
    {
        $payload = [
            'status' => 'REAL_MONEY_NOT_LICENSED',
            'code' => $e->errorCode(),
            'message' => $e->getMessage(),
        ];

        if ($request->expectsJson() || $request->is('api/*')) {
            return new JsonResponse($payload, 403);
        }

        // Browser request: flash and return to the page they were on.
        return back()
            ->with('error', __('real_money.not_licensed'))
            ->with('error_code', $e->errorCode())
            ->withInput();
    }
}
