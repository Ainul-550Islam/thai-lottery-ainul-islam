<?php

declare(strict_types=1);

namespace App\Services\Payment\Drivers;

use App\DTOs\Payment\GatewayDepositResponse;
use App\DTOs\Payment\GatewayWithdrawalResponse;
use App\DTOs\Payment\WebhookPayload;
use App\Enums\Currency;
use App\Enums\GatewayIntegrationStatus;
use App\Enums\WebhookEventType;
use App\Exceptions\FinancialException;
use App\Exceptions\PaymentWebhookException;
use App\Models\Deposit;
use App\Models\Withdrawal;
use App\Services\Payment\PaymentDecimalNormalizer;
use App\Support\LosslessJson;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Legacy Nagad compatibility prototype, not a verified live integration.
 *
 * The current local HMAC callback convention and single checkout request are
 * not proved against the merchant's provider contract. Readiness and public,
 * queued, and generic-envelope callback ingress remain closed until an actual
 * Nagad checkout, authentication and authoritative verification flow is
 * implemented and validated. Tests with local secrets are synthetic only.
 */
class NagadGateway extends AbstractPaymentGateway
{
    public function name(): string
    {
        return 'nagad';
    }

    public function label(): string
    {
        return 'Nagad';
    }

    public function status(): GatewayIntegrationStatus
    {
        return $this->isManualMode()
            ? GatewayIntegrationStatus::ConfiguredOnly
            : GatewayIntegrationStatus::PartiallyImplemented;
    }

    public function supportsCurrency(Currency $currency): bool
    {
        return $currency === Currency::BDT;
    }

    public function supportsDeposit(): bool
    {
        if (! parent::supportsDeposit()) {
            return false;
        }

        return ! $this->isManualMode() || $this->manualMerchantNumber() !== null;
    }

    /** True when this gateway runs the operator-verified manual rail. */
    private function isManualMode(): bool
    {
        return strtolower(trim((string) $this->config->get('payment.gateways.nagad.mode', 'api'))) === 'manual';
    }

    private function manualMerchantNumber(): ?string
    {
        $number = $this->config->get('payment.gateways.nagad.merchant_number');

        return is_string($number) && preg_match('/\A01[3-9][0-9]{8}\z/D', trim($number)) === 1 ? trim($number) : null;
    }

    private function manualDepositResponse(Deposit $deposit): GatewayDepositResponse
    {
        $number = $this->manualMerchantNumber();
        if ($number === null) {
            return GatewayDepositResponse::failed('Nagad manual deposit number is not configured.');
        }

        $name = trim((string) $this->config->get('payment.gateways.nagad.merchant_name', ''));

        // No provider call is made and no callback is trusted: the deposit stays
        // pending until an administrator verifies the TrxID and credits it.
        return GatewayDepositResponse::manual(
            providerReference: 'NAGAD-MANUAL-'.$deposit->reference_number,
            instructions: [
                'bank_name' => 'Nagad',
                'account_number' => $number,
                'account_name' => $name !== '' ? $name : null,
                'instructions' => 'Send the exact amount to this Nagad number, then submit your sender number and the Nagad TrxID for this deposit.',
                'reference' => $deposit->reference_number,
            ],
        );
    }

    public function initiateDeposit(Deposit $deposit, array $options = []): GatewayDepositResponse
    {
        if ($deposit->currency !== Currency::BDT) {
            throw FinancialException::withCode('payment_gateway_currency_unsupported', trans('payment_ops.errors.payment_gateway_currency_unsupported'), ['gateway' => $this->name(), 'currency' => $deposit->currency->value]);
        }

        if ($this->isManualMode()) {
            return $this->manualDepositResponse($deposit);
        }

        return app(\App\Services\Payment\Nagad\NagadCheckout::class)->initiate($deposit);
    }

    public function initiateWithdrawal(Withdrawal $withdrawal, array $options = []): GatewayWithdrawalResponse
    {
        return GatewayWithdrawalResponse::pending(
            providerReference: null,
            rawResponse: [],
            metadata: [
                'manual_disbursement_required' => true,
                'requires_b2c_disbursement' => true,
                'reconciliation_required' => true,
            ],
        );
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        if ($this->isManualMode()) {
            // Manual rail: no provider callback is ever trusted or accepted.
            return false;
        }

        $secret = $this->webhookSecret() ?? $this->appSecret();

        if (empty($secret)) {
            Log::warning('Nagad webhook rejected: secret is not configured.');

            return false;
        }

        $provided = (string) ($request->header('X-KM-Signature')
            ?: $request->header('X-Nagad-Signature')
            ?: $request->header('X-Signature', ''));

        if ($provided === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        return hash_equals($expected, $provided);
    }

    public function parseWebhook(Request $request): WebhookPayload
    {
        try {
            // Verify and parse the very same signed bytes. Ordinary JSON float
            // decoding can round 400.00000000000000001 to 400.0 before the
            // decimal validator sees it; duplicate keys can also select a
            // different financial fact from the one actually signed.
            $body = $request->getContent();
            $exact = LosslessJson::decode($body);
            $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($exact) || ! is_array($data) || ! str_starts_with(ltrim($body), '{')) {
                throw new \JsonException('Webhook JSON must be an object.');
            }
        } catch (\JsonException) {
            throw PaymentWebhookException::malformed('invalid or ambiguous JSON');
        }

        $paymentRef = (string) ($data['payment_ref_id'] ?? $data['paymentReferenceId'] ?? '');
        $orderId = (string) ($data['order_id'] ?? $data['orderId'] ?? $data['reference'] ?? '');
        $status = strtoupper((string) ($data['status'] ?? $data['payment_status'] ?? ''));
        $amountRaw = $exact['amount'] ?? null;
        try {
            $amount = PaymentDecimalNormalizer::normalizeInboundWebhookPositive($amountRaw, 2);
        } catch (\InvalidArgumentException) {
            $amount = null;
        }

        $currencyRaw = $data['currency'] ?? null;
        $currency = is_string($currencyRaw) ? Currency::tryFrom(strtoupper($currencyRaw)) : null;

        $eventType = match ($status) {
            'SUCCESS', 'COMPLETED' => WebhookEventType::DepositSuccess,
            'ABORTED', 'CANCELLED', 'CANCELED' => WebhookEventType::DepositCancelled,
            'FAILED', 'DECLINED' => WebhookEventType::DepositFailed,
            default => WebhookEventType::Unknown,
        };

        $eventId = ! empty($paymentRef) ? 'nagad_'.$paymentRef : 'nagad_evt_'.bin2hex(random_bytes(8));

        return new WebhookPayload(
            gateway: $this->name(),
            eventId: $eventId,
            eventType: $eventType,
            providerReference: ! empty($paymentRef) ? $paymentRef : $orderId,
            internalReference: ! empty($orderId) ? $orderId : null,
            amount: $amount,
            currency: $currency,
            isSuccess: $eventType->isSuccess(),
            failureReason: $eventType->isFailure() ? ($data['message'] ?? 'Nagad payment failed.') : null,
            rawData: $data,
            metadata: ['payment_ref_id' => $paymentRef],
        );
    }

    private function merchantId(): ?string
    {
        $id = $this->config->get('payment.gateways.nagad.merchant_id');

        return is_string($id) && trim($id) !== '' ? trim($id) : null;
    }

    private function appSecret(): ?string
    {
        $secret = $this->config->get('payment.gateways.nagad.app_secret');

        return is_string($secret) && trim($secret) !== '' ? trim($secret) : null;
    }

    private function baseUrl(): string
    {
        $custom = $this->config->get('payment.gateways.nagad.base_url');

        if (is_string($custom) && trim($custom) !== '') {
            return rtrim(trim($custom), '/');
        }

        $sandbox = (bool) $this->config->get('payment.gateways.nagad.sandbox', true);

        return $sandbox
            ? 'http://sandbox.mynagad.com:10080/remote-payment-gateway-1.0/api/dfs'
            : 'https://api.mynagad.com/api/dfs';
    }
}
