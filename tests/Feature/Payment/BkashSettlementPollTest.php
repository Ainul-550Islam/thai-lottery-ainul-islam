<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Enums\Currency;
use App\Enums\DepositStatus;
use App\Enums\PaymentMethod;
use App\Models\Deposit;
use App\Models\FinancialTransaction;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Services\Finance\Money;
use App\Services\Operations\ProviderReadinessService;
use App\Services\Payment\BkashSettlementPollService;
use App\Services\Payment\DepositCheckoutService;
use App\Services\Payment\Drivers\BkashGateway;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as OutboundRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * bKash's tokenized checkout posts no signed callback: the customer's browser returns and the MERCHANT must execute and
 * query the payment. These tests pin the settlement poll that does that from the server - with the real database and
 * the same provider fixtures as BkashOriginalCheckoutProofTest (copied from it, so the two can never drift apart).
 *
 * The provider is faked, so this proves OUR side of the contract. That bKash's real sandbox answers match is what the
 * sandbox acceptance checklist is for; nothing here claims it.
 */
final class BkashSettlementPollTest extends PaymentTestCase
{
    private const BASE = 'https://bkash.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'payment.currency.default' => 'BDT',
            'payment.country' => 'BD',
            'payment.markets.bkash' => ['currencies' => ['BDT'], 'countries' => ['BD']],
            'payment.gateways.bkash.enabled' => true,
            'payment.gateways.bkash.supports_deposit' => true,
            'payment.gateways.bkash.supported_currencies' => ['BDT'],
            'payment.gateways.bkash.username' => 'synthetic-user',
            'payment.gateways.bkash.password' => 'synthetic-password',
            'payment.gateways.bkash.base_url' => self::BASE,
            'payment.gateways.bkash.mode' => 'api',
            'payment.gateways.bkash.settlement_poll.enabled' => true,
        ]);
    }

    /** @return array{user: \App\Models\User, wallet: \App\Models\Wallet, deposit: Deposit, payment: Payment} */
    private function fixture(string $suffix): array
    {
        $f = $this->createPlayer('0.00', Currency::BDT);
        $paymentId = 'PAYMENT-'.$suffix;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (OutboundRequest $request) use ($paymentId) {
            $this->assertSame(0, DB::transactionLevel(), 'No application SQL transaction may span a provider request.');
            if (str_ends_with($request->url(), '/tokenized/checkout/token/grant')) {
                return Http::response(['statusCode' => '0000', 'id_token' => 'synthetic-token']);
            }
            if (str_ends_with($request->url(), '/tokenized/checkout/create')) {
                $this->assertSame('BDT', $request['currency']);
                $this->assertSame('100.00', $request['amount']);
                return Http::response(['statusCode' => '0000', 'paymentID' => $paymentId,
                    'bkashURL' => 'https://checkout.example.test/synthetic']);
            }
            $this->fail('Unexpected provider request: '.$request->url());
        });
        $out = app(DepositCheckoutService::class)->execute(
            $f['wallet'], Money::of('100.00', Currency::BDT), PaymentMethod::Bkash, 'bkash-checkout-'.$suffix, [], app(BkashGateway::class),
        );
        $f['deposit'] = $out['deposit'];
        $f['payment'] = $out['payment'];
        $this->assertSame($paymentId, $f['payment']->gateway_reference);
        Http::swap(new Factory);
        Http::preventStrayRequests();

        return $f;
    }

    /** @param array<string, mixed> $override */
    private function fakeStatus(array $f, string $transactionId, array $override = [], bool $needsExecute = false, ?\Closure $duringQuery = null): void
    {
        $queries = 0;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (OutboundRequest $request) use ($f, $transactionId, $override, $needsExecute, $duringQuery, &$queries) {
            $this->assertSame(0, DB::transactionLevel(), 'Provider HTTP must be outside the owned SQL transaction.');
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            if (str_ends_with($request->url(), '/tokenized/checkout/token/grant')) {
                return Http::response(['statusCode' => '0000', 'id_token' => 'synthetic-token']);
            }
            if (str_ends_with($request->url(), '/tokenized/checkout/payment/status')) {
                $queries++;
                $this->assertSame($f['payment']->gateway_reference, $request['paymentID']);
                if ($duringQuery) {
                    $duringQuery();
                }
                $data = [
                    'statusCode' => '0000',
                    'paymentID' => $f['payment']->gateway_reference,
                    // Query Payment uses merchantInvoice, unlike create/execute.
                    'merchantInvoice' => $f['deposit']->reference_number,
                    'amount' => '100.00',
                    'currency' => 'BDT',
                    'transactionStatus' => $needsExecute && $queries === 1 ? 'Initiated' : 'Completed',
                    'trxID' => $transactionId,
                ];

                return Http::response(array_replace($data, $override));
            }
            if (str_ends_with($request->url(), '/tokenized/checkout/execute')) {
                $this->assertSame('POST', $request->method());
                $this->assertSame($f['payment']->gateway_reference, $request['paymentID']);
                return Http::response(['statusCode' => '0000']);
            }
            $this->fail('Unexpected provider request: '.$request->url());
        });
    }

    private function poll(): BkashSettlementPollService
    {
        return app(BkashSettlementPollService::class);
    }

    private function assertNothingCredited(array $f): void
    {
        $this->assertSame('0.00', (string) $f['wallet']->fresh()->balance);
        $this->assertSame(DepositStatus::Pending, $f['deposit']->fresh()->status);
        $this->assertNull($f['deposit']->fresh()->financial_transaction_id);
        $this->assertSame(0, FinancialTransaction::query()->count());
    }

    public function test_a_checkout_the_customer_has_approved_is_executed_verified_and_credited_once(): void
    {
        $f = $this->fixture('POLL-ONE');
        $this->fakeStatus($f, 'TRANSACTION-POLL-ONE', ['verificationStatus' => 'Complete'], true);

        $outcome = $this->poll()->settle($f['deposit']->reference_number);

        $this->assertSame(BkashSettlementPollService::SETTLED, $outcome['outcome']);
        $this->assertSame('100.00', (string) $f['wallet']->fresh()->balance);
        $this->assertSame(DepositStatus::Confirmed, $f['deposit']->fresh()->status);
        $this->assertSame(1, FinancialTransaction::query()->count());
        $this->assertSame(2, LedgerEntry::query()->count());
        Http::assertSentCount(4); // grant, query, execute, query

        // A second look - even after a cache restart - credits nothing more.
        Cache::flush();
        $this->fakeStatus($f, 'TRANSACTION-POLL-ONE');
        $this->poll()->settle($f['deposit']->reference_number);

        $this->assertSame('100.00', (string) $f['wallet']->fresh()->balance);
        $this->assertSame(1, FinancialTransaction::query()->count());
        $this->assertSame(2, LedgerEntry::query()->count());
    }

    public function test_a_payment_bkash_already_completed_is_credited_without_a_second_execute(): void
    {
        $f = $this->fixture('POLL-DONE');
        $this->fakeStatus($f, 'TRANSACTION-POLL-DONE');

        $this->assertSame(BkashSettlementPollService::SETTLED, $this->poll()->settle($f['deposit']->reference_number)['outcome']);
        $this->assertSame('100.00', (string) $f['wallet']->fresh()->balance);
        Http::assertSentCount(2); // grant, query
    }

    public function test_a_customer_who_has_not_verified_in_bkash_yet_is_left_waiting_and_nothing_moves(): void
    {
        $f = $this->fixture('POLL-WAIT');
        $this->fakeStatus($f, 'TRANSACTION-POLL-WAIT', ['transactionStatus' => 'Initiated', 'verificationStatus' => 'Incomplete']);

        $outcome = $this->poll()->settle($f['deposit']->reference_number);

        $this->assertSame(BkashSettlementPollService::WAITING, $outcome['outcome']);
        $this->assertNothingCredited($f);
        Http::assertSentCount(2); // grant, query - never an execute
    }

    public function test_facts_that_do_not_match_the_original_checkout_never_credit(): void
    {
        foreach ([['amount' => '99.00'], ['currency' => 'USD'], ['paymentID' => 'OTHER-PAYMENT'], ['merchantInvoice' => 'OTHER-INVOICE']] as $i => $override) {
            $f = $this->fixture('POLL-BAD-'.$i);
            $this->fakeStatus($f, 'TRANSACTION-BAD-'.$i, $override);

            $outcome = $this->poll()->settle($f['deposit']->reference_number);

            $this->assertNotSame(BkashSettlementPollService::SETTLED, $outcome['outcome'], json_encode($override));
            $this->assertNothingCredited($f);
        }
    }

    public function test_a_reference_that_is_not_a_bkash_checkout_is_skipped_without_any_request(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();

        $outcome = $this->poll()->settle('NO-SUCH-DEPOSIT');

        $this->assertSame(BkashSettlementPollService::SKIPPED, $outcome['outcome']);
        Http::assertNothingSent();
    }

    public function test_a_sweep_settles_the_recent_pending_checkout_and_leaves_old_ones_alone(): void
    {
        $recent = $this->fixture('POLL-RECENT');
        $old = $this->fixture('POLL-OLD');
        Deposit::query()->whereKey($old['deposit']->id)->update(['created_at' => now()->subHours(3)]);

        $this->assertSame([$recent['deposit']->reference_number], $this->poll()->candidates(10, 45));

        $this->fakeStatus($recent, 'TRANSACTION-POLL-RECENT');
        $report = $this->poll()->sweep(10, 45);

        $this->assertTrue($report['enabled']);
        $this->assertSame(1, $report['checked']);
        $this->assertSame([BkashSettlementPollService::SETTLED => 1], $report['counts']);
        $this->assertSame('100.00', (string) $recent['wallet']->fresh()->balance);
        $this->assertSame('0.00', (string) $old['wallet']->fresh()->balance);
        $this->assertSame([], $this->poll()->candidates(10, 45), 'A settled deposit is no longer a candidate.');
    }

    public function test_the_poll_does_nothing_in_manual_mode_or_when_switched_off(): void
    {
        $f = $this->fixture('POLL-OFF');
        Http::swap(new Factory);
        Http::preventStrayRequests();

        config(['payment.gateways.bkash.mode' => 'manual']);
        $this->assertFalse($this->poll()->enabled());
        $this->assertSame(['enabled' => false, 'checked' => 0, 'counts' => [], 'results' => []], $this->poll()->sweep());

        config(['payment.gateways.bkash.mode' => 'api', 'payment.gateways.bkash.settlement_poll.enabled' => false]);
        $this->assertFalse($this->poll()->enabled());

        config(['payment.gateways.bkash.settlement_poll.enabled' => true, 'payment.gateways.bkash.enabled' => false]);
        $this->assertFalse($this->poll()->enabled());

        Http::assertNothingSent();
        $this->assertNothingCredited($f);
    }

    public function test_the_command_settles_one_deposit_and_reports_it(): void
    {
        $f = $this->fixture('POLL-CMD');
        $this->fakeStatus($f, 'TRANSACTION-POLL-CMD');

        $this->artisan('payments:bkash-settle', ['--reference' => $f['deposit']->reference_number])
            ->expectsOutputToContain('settled')
            ->assertExitCode(0);

        $this->assertSame('100.00', (string) $f['wallet']->fresh()->balance);
    }

    public function test_the_command_is_a_quiet_no_op_when_the_poll_does_not_apply(): void
    {
        config(['payment.gateways.bkash.mode' => 'manual']);

        $this->artisan('payments:bkash-settle')->expectsOutputToContain('poll is off')->assertExitCode(0);
    }

    public function test_the_return_pages_still_change_nothing(): void
    {
        $f = $this->fixture('POLL-PAGE');
        $this->fakeStatus($f, 'TRANSACTION-POLL-PAGE');
        $this->actingAs($f['user']);

        $this->get('/payment/success?reference='.$f['deposit']->reference_number.'&paymentID='.$f['payment']->gateway_reference.'&status=success')->assertOk();

        $this->assertNothingCredited($f);
        Http::assertNothingSent();
    }

    public function test_the_attestation_clears_the_finding_only_when_it_is_exactly_true_and_the_poll_is_on(): void
    {
        $finding = 'bkash_callback_authentication_unverified';
        $issues = fn (): array => app(ProviderReadinessService::class)->gateway('bkash', 'deposit')->issues;

        $this->assertContains($finding, $issues(), 'By default the finding stays.');

        foreach (['true', 1, '1', 'yes', 'on'] as $loose) {
            config(['payment.gateways.bkash.contract_verified' => $loose]);
            $this->assertContains($finding, $issues(), 'A loose value ['.json_encode($loose).'] must not clear it.');
        }

        config(['payment.gateways.bkash.contract_verified' => true, 'payment.gateways.bkash.settlement_poll.enabled' => false]);
        $this->assertContains($finding, $issues(), 'An attestation is meaningless without the poll.');

        config(['payment.gateways.bkash.settlement_poll.enabled' => true]);
        $this->assertNotContains($finding, $issues());

        // Callback ingress for bKash stays closed whatever is attested: bKash posts no callback to ingest.
        $result = $this->webhookService()->handleWebhookRequest('bkash', \Illuminate\Http\Request::create('/webhooks/bkash', 'POST', [], [], [], [], '{}'));
        $this->assertFalse($result->success);
        $this->assertSame('bkash_callback_authentication_unverified', $result->metadata['error_code']);
    }
}
