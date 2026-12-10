<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Exceptions\FinancialException;
use App\Exceptions\PaymentWebhookException;
use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PaymentWebhookService;
use App\Services\Payment\ProviderCallbackState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * GET /payments/bkash/callback/{state}  (payments.bkash.callback): where bKash sends the customer's browser back.
 *
 * Authentication: the {state} in the path is the signed token BkashGateway put into the callbackURL when it created the
 * payment (ProviderCallbackState); no valid token, no provider call. Authority for the money: BkashGateway::parseWebhook
 * ties the callback to the original checkout and then executes and queries the payment with bKash (amount, currency,
 * invoice, trxID and status must all match); only the verified payload is handed to PaymentWebhookService, which settles
 * once (idempotent). The query string's status and paymentID are only hints for which branch to try; "status=success"
 * alone never credits anything. The generic webhook ingress for bKash stays closed, this is the one verified path.
 */
final class BkashCallbackController extends Controller
{
    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly PaymentWebhookService $webhooks,
    ) {
    }

    public function __invoke(Request $request, string $state): RedirectResponse
    {
        $claims = ProviderCallbackState::verify('bkash', $state);
        if ($claims === null) {
            abort(403, 'This payment link is invalid or has expired.');
        }

        $reference = $claims['reference'];
        $to = static fn (string $key, string $default): RedirectResponse => redirect()->to(url((string) config('payment.callback.'.$key, $default)).'?reference='.rawurlencode($reference));

        $status = strtolower((string) $request->query('status', ''));
        $paymentId = (string) $request->query('paymentID', '');

        if (in_array($status, ['cancel', 'cancelled', 'canceled'], true)) {
            return $to('cancel_url', '/payment/cancel');
        }

        $deposit = Deposit::query()->where('reference_number', $reference)->first();
        if ($status !== 'success' || $paymentId === '' || $deposit === null
            || (int) $deposit->getKey() !== $claims['deposit_id'] || (int) $deposit->user_id !== $claims['user_id']) {
            return $to('failure_url', '/payment/failure');
        }

        $verified = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode([
            'paymentID' => $paymentId,
            'merchantInvoiceNumber' => $reference,
            'transactionStatus' => 'Completed',
        ], JSON_THROW_ON_ERROR));
        $verified->attributes->set('webhook.signature_verified', true);
        $verified->attributes->set('webhook.gateway', 'bkash');

        try {
            $payload = $this->gateways->driver('bkash')->parseWebhook($verified);
            $result = $this->webhooks->processWebhookPayload($payload);
        } catch (FinancialException|PaymentWebhookException $e) {
            Log::warning('bKash callback could not be verified or settled', ['reference' => $reference, 'error_class' => $e::class]);

            return $to('failure_url', '/payment/failure');
        }

        $ok = property_exists($result, 'success') ? (bool) $result->success : (method_exists($result, 'isSuccess') ? (bool) $result->isSuccess() : false);

        return $ok ? $to('success_url', '/payment/success') : $to('failure_url', '/payment/failure');
    }
}
