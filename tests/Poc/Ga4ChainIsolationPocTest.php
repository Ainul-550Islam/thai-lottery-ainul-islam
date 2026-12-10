<?php

declare(strict_types=1);

namespace Tests\Poc;

use App\Enums\DepositStatus;
use App\Enums\PaymentMethod;
use App\Jobs\SendConversionEventJob;
use App\Models\Deposit;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * PoC tests for the GA4 chain's blast radius: what happens to the MONEY event when analytics is off, misconfigured or down.
 * Each test asserts the SAFE property; a failure message starts with "WEAKNESS CONFIRMED:".
 * (DatabaseTruncation, not RefreshDatabase: the money events are afterCommit; see tests/Feature/Analytics/ConversionChainTest.)
 */
final class Ga4ChainIsolationPocTest extends TestCase
{
    use DatabaseTruncation;

    private function browserWithGaCookie(): void
    {
        app()->instance('request', Request::create('/', 'POST', [], ['_ga' => 'GA1.1.111111111.222222222']));
    }

    private function confirmADeposit(): Deposit
    {
        $deposit = Deposit::factory()->create([
            'user_id' => User::factory()->create()->id,
            'status' => DepositStatus::Pending,
            'method' => PaymentMethod::PromptPay,
        ]);
        $deposit->forceFill(['status' => DepositStatus::Confirmed])->save();

        return $deposit->fresh();
    }

    /**
     * P4a - target: the Deposit save -> MoneyChainRealtimeObserver -> TrackDepositConversion -> SendConversionEventJob ->
     * Ga4MeasurementProtocol chain. Probe: GA4 answers 500 for every call. Safe property: the deposit is Confirmed exactly as
     * without analytics, nothing throws, and nothing is retried (two events = exactly two attempts).
     */
    public function test_poc_p4a_a_ga4_server_error_does_not_touch_the_deposit_and_is_not_retried(): void
    {
        Config::set('services.analytics.enabled', true);
        Config::set('services.analytics.ga4_measurement_id', 'G-POC1234');
        Config::set('services.analytics.ga4_api_secret', 'SECRET_POC_123');
        Config::set('services.analytics.identity_salt', 'poc-salt');
        Http::fake(['https://www.google-analytics.com/*' => Http::response('', 500)]);
        $this->browserWithGaCookie();

        $deposit = $this->confirmADeposit();

        $this->assertSame(DepositStatus::Confirmed, $deposit->status, 'WEAKNESS CONFIRMED: a GA4 outage changed the money state');
        $this->assertCount(2, Http::recorded(), 'WEAKNESS CONFIRMED: a failed GA4 call was retried (deposit + first_deposit = 2 attempts, no more)');
    }

    /**
     * P4b - same probe, but the transport itself throws (connection refused / timeout). Safe property: no exception escapes
     * into the code that saved the deposit, and the deposit is Confirmed.
     */
    public function test_poc_p4b_a_ga4_connection_failure_does_not_escape_into_the_money_save(): void
    {
        Config::set('services.analytics.enabled', true);
        Config::set('services.analytics.ga4_measurement_id', 'G-POC1234');
        Config::set('services.analytics.ga4_api_secret', 'SECRET_POC_123');
        Config::set('services.analytics.identity_salt', 'poc-salt');
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });
        $this->browserWithGaCookie();

        try {
            $deposit = $this->confirmADeposit();
        } catch (\Throwable $e) {
            $this->fail('WEAKNESS CONFIRMED: a GA4 connection failure escaped into the deposit save: '.$e::class.': '.$e->getMessage());
        }

        $this->assertSame(DepositStatus::Confirmed, $deposit->status);
    }

    /**
     * P5a - target: the shipped defaults. Safe property: with analytics OFF a confirmed deposit queues no conversion job and
     * makes no outbound HTTP call.
     */
    public function test_poc_p5a_with_the_shipped_defaults_nothing_is_queued_and_nothing_is_sent(): void
    {
        $this->assertFalse((bool) config('services.analytics.enabled'), 'this PoC is about the shipped default');
        Http::fake();
        Queue::fake();
        $this->browserWithGaCookie();

        $this->confirmADeposit();

        Queue::assertNotPushed(SendConversionEventJob::class);
        Http::assertNothingSent();
        $this->addToAssertionCount(1);
    }

    /**
     * P5b - analytics switched ON but no property configured (a half-finished rollout). Safe property: nothing leaves, and
     * nothing is queued to a destination that does not exist.
     */
    public function test_poc_p5b_enabled_without_a_measurement_id_or_secret_sends_nothing(): void
    {
        Config::set('services.analytics.enabled', true);
        Config::set('services.analytics.ga4_measurement_id', '');
        Config::set('services.analytics.ga4_api_secret', '');
        Http::fake();
        $this->browserWithGaCookie();

        $this->confirmADeposit();

        Http::assertNothingSent();
        $this->addToAssertionCount(1);
    }
}
