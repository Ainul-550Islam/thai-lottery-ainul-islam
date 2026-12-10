<?php

declare(strict_types=1);

namespace App\Services\Payment\Nagad;

use App\Enums\DepositStatus;
use App\Enums\Currency;
use App\Enums\WebhookEventType;
use App\DTOs\Payment\GatewayDepositResponse;
use App\DTOs\Payment\WebhookPayload;
use App\Exceptions\FinancialException;
use App\Models\Deposit;
use App\Services\Payment\DepositCheckoutService;
use App\Services\Payment\PaymentDecimalNormalizer;
use App\Services\Payment\ProviderCallbackState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Nagad API mode for a deposit: create the checkout (initialize + complete) and, when the customer returns, turn Nagad's own
 * verify answer into a payload for PaymentWebhookService. The return URL is authenticated by ProviderCallbackState; the money
 * is decided only by Nagad's verify API, and only after the local original checkout is proven (before any request is made).
 */
final class NagadCheckout
{
    /** Nagad's own order id for a deposit: letters and digits only (the deposit reference keeps its hyphens locally). */
    public static function orderIdFor(string $reference): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $reference));
    }

    public function client(): ?NagadCheckoutClient
    {
        $cfg = (array) config('payment.gateways.nagad', []);
        $merchant = trim((string) ($cfg['merchant_id'] ?? ''));
        $private = trim((string) ($cfg['private_key'] ?? ''));
        $public = trim((string) ($cfg['public_key'] ?? $cfg['pg_public_key'] ?? '')); // Nagad's PG public key (NAGAD_PUBLIC_KEY)
        if ($merchant === '' || $private === '' || $public === '') {
            return null;
        }

        $custom = trim((string) ($cfg['base_url'] ?? ''));
        $base = $custom !== '' ? rtrim($custom, '/') : ((bool) ($cfg['sandbox'] ?? true)
            ? 'http://sandbox.mynagad.com:10080/remote-payment-gateway-1.0/api/dfs'
            : 'https://api.mynagad.com/api/dfs');

        return new NagadCheckoutClient($base, $merchant, $private, $public);
    }

    public function initiate(Deposit $deposit): GatewayDepositResponse
    {
        $client = $this->client();
        if ($client === null) {
            return GatewayDepositResponse::failed('Nagad merchant configuration is incomplete.', [], ['gateway' => 'nagad', 'reason' => 'configuration_incomplete']);
        }

        $reference = (string) $deposit->reference_number;
        $order = self::orderIdFor($reference);
        $ip = (string) (request()->ip() ?? '127.0.0.1');
        try {
            $init = $client->initialize($order, $ip);
            $callback = route('payments.nagad.callback', ['state' => ProviderCallbackState::issue('nagad', $reference, (int) $deposit->getKey(), (int) $deposit->user_id)]);
            $done = $client->complete($init['paymentReferenceId'], $order, bcadd((string) $deposit->amount, '0', 2), $init['challenge'], $callback, $ip, ['reference' => $reference]);
        } catch (NagadCheckoutException $e) {
            Log::warning('Nagad checkout could not be created', ['reference' => $reference, 'reason' => $e->reason]);

            return GatewayDepositResponse::failed('Nagad payment initialization failed.', [], ['gateway' => 'nagad', 'reason' => $e->reason]);
        }

        return GatewayDepositResponse::redirect(
            url: $done['callBackUrl'],
            providerReference: $init['paymentReferenceId'],
            rawResponse: ['paymentReferenceId' => $init['paymentReferenceId'], 'status' => 'Success'],
            metadata: ['paymentReferenceId' => $init['paymentReferenceId']],
        );
    }

    /**
     * @throws FinancialException when the original checkout is not proven, or Nagad's answer does not match the obligation
     */
    public function verifiedPayload(string $paymentRefId, string $reference): WebhookPayload
    {
        $orderId = self::orderIdFor($reference);
        // 1. The local obligation first: no credential-bearing request is made for a return that is not ours.
        $expected = DB::transaction(function () use ($paymentRefId, $reference): string {
            $candidate = Deposit::query()->where('reference_number', $reference)->first();
            if ($candidate === null) {
                throw FinancialException::withCode('nagad_payment_verification_failed', 'The deposit for this Nagad return does not exist.');
            }
            [$row, , , , $original] = app(DepositCheckoutService::class)->lockedNagadSettlement($candidate);
            $open = in_array($row->status, [DepositStatus::Pending, DepositStatus::Approved, DepositStatus::Processing], true);
            if (! $open || ! hash_equals((string) $original, $paymentRefId) || ! hash_equals((string) $row->reference_number, $reference)) {
                throw FinancialException::withCode('nagad_payment_verification_failed', 'The Nagad return does not match the original checkout.');
            }

            return bcadd((string) $row->amount, '0', 2);
        });

        // 2. Nagad decides.
        $client = $this->client() ?? throw FinancialException::withCode('nagad_payment_verification_failed', 'Nagad merchant configuration is incomplete.');
        try {
            $v = $client->verify($paymentRefId);
        } catch (NagadCheckoutException $e) {
            throw FinancialException::withCode('nagad_payment_verification_failed', 'Nagad could not verify the payment.', ['reason' => $e->reason], $e);
        }

        $merchant = trim((string) config('payment.gateways.nagad.merchant_id'));
        $amount = PaymentDecimalNormalizer::normalizeInboundWebhookPositive($v['amount'] ?? null, 2);
        $issuer = trim((string) ($v['issuerPaymentRefNo'] ?? ''));
        $ok = (string) ($v['status'] ?? '') === 'Success'
            && (string) ($v['statusCode'] ?? '') === '000'
            && hash_equals($paymentRefId, (string) ($v['paymentRefId'] ?? ''))
            && hash_equals($orderId, (string) ($v['orderId'] ?? ''))
            && hash_equals($merchant, (string) ($v['merchantId'] ?? ''))
            && $amount !== null && bccomp($amount, $expected, 2) === 0
            && $issuer !== '';
        if (! $ok) {
            throw FinancialException::withCode('nagad_payment_verification_failed', 'Nagad reports a different or unsuccessful payment.');
        }

        return new WebhookPayload(
            gateway: 'nagad',
            eventId: 'nagad_evt_'.hash('sha256', $paymentRefId.'|'.$issuer),
            eventType: WebhookEventType::DepositSuccess,
            providerReference: $paymentRefId,
            internalReference: $reference,
            amount: $amount,
            currency: Currency::BDT,
            isSuccess: true,
            failureReason: null,
            rawData: ['paymentRefId' => $paymentRefId, 'orderId' => $orderId, 'reference' => $reference, 'status' => 'Success', 'statusCode' => '000', 'issuerPaymentRefNo' => $issuer],
            metadata: ['paymentRefId' => $paymentRefId, 'issuerPaymentRefNo' => $issuer],
        );
    }
}
