<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Exceptions\FinancialException;
use App\Exceptions\PaymentWebhookException;
use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Services\Payment\Nagad\NagadCheckout;
use App\Services\Payment\PaymentWebhookService;
use App\Services\Payment\ProviderCallbackState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * GET /payments/nagad/callback/{state}  (payments.nagad.callback): where Nagad sends the customer's browser back
 * (payment_ref_id, order_id, status, status_code, message in the query).
 *
 * Authentication: the {state} in the path is the signed token NagadCheckout put into the merchantCallbackURL; no valid
 * token, no provider call. Authority for the money: NagadCheckout::verifiedPayload proves the original local checkout and
 * then asks Nagad's verify API (order, payment reference, merchant, amount, status 000, issuer reference must all match).
 * Only that payload reaches PaymentWebhookService, which settles once. The query string's status only picks a branch;
 * "status=Success" alone never credits anything. The generic Nagad webhook ingress stays closed.
 */
final class NagadCallbackController extends Controller
{
    public function __construct(
        private readonly NagadCheckout $checkout,
        private readonly PaymentWebhookService $webhooks,
    ) {
    }

    public function __invoke(Request $request, string $state): RedirectResponse
    {
        $claims = ProviderCallbackState::verify('nagad', $state);
        if ($claims === null) {
            abort(403, 'This payment link is invalid or has expired.');
        }

        $reference = $claims['reference'];
        $to = static fn (string $key, string $default): RedirectResponse => redirect()->to(url((string) config('payment.callback.'.$key, $default)).'?reference='.rawurlencode($reference));

        $status = strtolower((string) $request->query('status', ''));
        $paymentRef = (string) $request->query('payment_ref_id', '');
        $order = (string) $request->query('order_id', '');

        if (in_array($status, ['aborted', 'cancel', 'cancelled', 'canceled'], true)) {
            return $to('cancel_url', '/payment/cancel');
        }

        $deposit = Deposit::query()->where('reference_number', $reference)->first();
        if ($status !== 'success' || $paymentRef === '' || $deposit === null
            || ($order !== '' && ! hash_equals(NagadCheckout::orderIdFor($reference), $order))
            || (int) $deposit->getKey() !== $claims['deposit_id'] || (int) $deposit->user_id !== $claims['user_id']) {
            return $to('failure_url', '/payment/failure');
        }

        try {
            $result = $this->webhooks->processWebhookPayload($this->checkout->verifiedPayload($paymentRef, $reference));
        } catch (FinancialException|PaymentWebhookException $e) {
            Log::warning('Nagad callback could not be verified or settled', ['reference' => $reference, 'error_class' => $e::class]);

            return $to('failure_url', '/payment/failure');
        }

        return $result->success ? $to('success_url', '/payment/success') : $to('failure_url', '/payment/failure');
    }
}
