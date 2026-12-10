<?php

declare(strict_types=1);

namespace Tests\Poc;

use App\Enums\Currency;
use App\Services\Payment\PromptPayPaymentService;
use Tests\TestCase;

/**
 * PoC tests for App\Services\Payment\PromptPayPaymentService, which nothing in app/, routes/, config/ or tests/ references.
 * The live PromptPay lane is PromptPayGateway + PromptPayQrGeneratorService (merchant_id, unit-tested); this class is a second,
 * older implementation of the same QR payload.
 *
 * Both tests are RED by design: they document defects that cost nothing today only because no caller exists. The owner decision
 * they feed is "delete the duplicate, or revive it" (reviving would create a second QR writer next to the tested one).
 * Each asserts the SAFE/CONSISTENT property; a failure message starts with "WEAKNESS CONFIRMED".
 */
final class DormantPromptPayServicePocTest extends TestCase
{
    /**
     * P13a - target: every refusal path in the class is written `throw \InvalidArgumentException(...)` WITHOUT `new` (7 places),
     * which PHP evaluates as a call to an undefined function. Probe: ask for a QR in a currency the class refuses (USD) with
     * the service enabled. Safe property: the refusal is an InvalidArgumentException that carries the reason.
     */
    public function test_poc_p13a_a_refusal_is_an_invalid_argument_exception_not_a_fatal_error(): void
    {
        config([
            'payment.gateways.promptpay.enabled' => true,
            'payment.gateways.promptpay.target' => '0812345678',
            'payment.gateways.promptpay.merchant_id' => '0812345678',
        ]);

        try {
            app(PromptPayPaymentService::class)->createPaymentRequest('REF-1', '10.00', Currency::USD);
            $this->fail('the class must refuse a non-THB request');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        } catch (\Throwable $e) {
            $this->fail('WEAKNESS CONFIRMED: the refusal threw '.$e::class.' ("'.$e->getMessage().'") instead of InvalidArgumentException');
        }
    }

    /**
     * P13b - target: PromptPayPaymentService::isEnabled() reads payment.gateways.promptpay.target; config/payment.php defines
     * merchant_id and no "target". Probe: switch the lane on with the key the real configuration (and PromptPayGateway) uses.
     * Safe/consistent property: the service agrees with the live lane that a configured merchant_id means "can issue a QR".
     */
    public function test_poc_p13b_the_service_reads_the_same_merchant_key_as_the_live_lane(): void
    {
        $this->assertFalse(config()->has('payment.gateways.promptpay.target'), 'this PoC is about the shipped config: it defines no "target"');

        config([
            'payment.gateways.promptpay.enabled' => true,
            'payment.gateways.promptpay.merchant_id' => '0812345678',
        ]);

        $this->assertTrue(
            app(PromptPayPaymentService::class)->isEnabled(),
            'WEAKNESS CONFIRMED (consistency): with enabled=true and merchant_id set, the service still reports disabled because it reads an undefined "target" key'
        );
    }
}
