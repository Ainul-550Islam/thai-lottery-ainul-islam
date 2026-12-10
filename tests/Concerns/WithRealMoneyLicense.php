<?php

declare(strict_types=1);

namespace Tests\Concerns;

/**
 * The real-money licence gate (App\Http\Middleware\GuardRealMoneyRoutes) refuses every route in
 * config('real_money.guarded_routes') with 403 REAL_MONEY_NOT_LICENSED while the master switch is open and the
 * licence is incomplete. A test that opens the switch (config(['real_money.enabled' => true])) and then calls one of
 * those routes over HTTP therefore needs a licence too:
 *
 *     use Tests\Concerns\WithRealMoneyLicense;
 *
 *     config(['real_money.enabled' => true]);
 *     $this->grantRealMoneyLicense();
 *
 * Tests that call the money services directly (DepositService, WithdrawalService, BetPurchaseService, the lifecycle
 * proof tests) never pass through the gate and need nothing.
 */
trait WithRealMoneyLicense
{
    /**
     * Give the running test a complete, signed, unexpired licence that covers $country (default: the deployment's
     * market, payment.country).
     */
    protected function grantRealMoneyLicense(?string $country = null): void
    {
        $country = strtoupper(trim($country ?? (string) config('payment.country', 'TH')));

        config([
            'real_money.license' => [
                'issuer' => 'Test Licensing Authority',
                'scope' => 'thai-lottery-betting',
                'expiry' => date('Y-m-d', strtotime('+1 year')),
                'countries' => $country,
                'signature' => 'test-signature',
            ],
            'real_money.authorized_countries' => [$country],
        ]);
    }
}
