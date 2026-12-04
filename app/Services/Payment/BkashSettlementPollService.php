<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\DTOs\Payment\PaymentProcessingResult;
use App\Enums\Currency;
use App\Enums\DepositStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\FinancialException;
use App\Models\Deposit;
use App\Services\Payment\Drivers\BkashGateway;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Completes bKash API-mode deposits from the SERVER, proved only by bKash's own answers.
 *
 * WHY THIS EXISTS
 * bKash's tokenized checkout does not post a signed callback. It sends the customer's browser back to the callback
 * URL and expects the MERCHANT to Execute the payment and Query it. Here the browser return pages are presentation
 * only (BrowserPaymentCallbackTest pins that) and callback ingress for bKash stays closed, so nothing ever executed
 * the payment: a customer could approve in the bKash app and the deposit would stay pending until it expired.
 *
 * WHAT IT DOES
 * For each recent pending bKash checkout this service asks BkashGateway::verifiedPayloadFor(), which names the
 * original checkout from OUR records, re-proves invoice, amount, currency and paymentID against bKash's status
 * response, executes only when bKash itself reports the customer has verified, and returns the payload a verified
 * callback would have produced. The payload then goes through PaymentWebhookService::processWebhookPayload() - the
 * same replay-guarded, binding-checked, idempotent path every other deposit uses - so a second look at an already
 * settled deposit credits nothing.
 *
 * WHAT IT NEVER DOES
 * It never trusts the browser, a request, or a client-supplied identifier; it never credits on its own; it never
 * touches a deposit that is not a bKash API-mode checkout; and it is not consulted by the admission gate, because a
 * payment the customer already made must be recorded even when new money is halted (settlement is deliberately
 * ungated, see MoneyEntryPointCoverageTest).
 */
final class BkashSettlementPollService
{
    public const SETTLED = 'settled';

    public const ALREADY_SETTLED = 'already_settled';

    /** The customer has not finished in bKash yet, or bKash could not be reached: nothing moved, try again. */
    public const WAITING = 'waiting';

    /** bKash's facts disagree with ours. Nothing was credited and an operator should look. */
    public const CONFLICT = 'conflict';

    /** Not a bKash API-mode checkout this service may settle. */
    public const SKIPPED = 'skipped';

    public const UNAVAILABLE = 'unavailable';

    private const DEFAULT_BATCH = 50;

    private const DEFAULT_MAX_AGE_MINUTES = 45;

    public function __construct(
        private readonly BkashGateway $bkash,
        private readonly PaymentWebhookService $webhooks,
        private readonly Repository $config,
    ) {}

    /** Does anything need polling here at all? Off unless bKash is enabled in API mode and the poll is on. */
    public function enabled(): bool
    {
        return $this->bkash->settlementPollApplies()
            && $this->config->get('payment.gateways.bkash.settlement_poll.enabled') === true;
    }

    public function batch(): int
    {
        return max(1, min(200, (int) $this->config->get('payment.gateways.bkash.settlement_poll.batch', self::DEFAULT_BATCH)));
    }

    public function maxAgeMinutes(): int
    {
        return max(5, min(1440, (int) $this->config->get('payment.gateways.bkash.settlement_poll.max_age_minutes', self::DEFAULT_MAX_AGE_MINUTES)));
    }

    /**
     * References of the recent bKash deposits still waiting for their money, oldest first. Manual-mode deposits carry no
     * provider reference and are never listed.
     *
     * @return list<string>
     */
    public function candidates(?int $limit = null, ?int $maxAgeMinutes = null): array
    {
        return Deposit::query()
            ->where('method', PaymentMethod::Bkash->value)
            ->where('currency', Currency::BDT->value)
            ->whereIn('status', [DepositStatus::Pending->value, DepositStatus::Approved->value, DepositStatus::Processing->value])
            ->whereNotNull('provider_reference')
            ->where('created_at', '>=', now()->subMinutes($maxAgeMinutes ?? $this->maxAgeMinutes()))
            ->orderBy('id')
            ->limit($limit ?? $this->batch())
            ->pluck('reference_number')
            ->map(static fn ($reference): string => (string) $reference)
            ->all();
    }

    /**
     * Check one deposit with bKash and settle it if, and only if, bKash proves it.
     *
     * @return array{reference: string, outcome: string, detail: ?string}
     */
    public function settle(string $reference): array
    {
        try {
            $payload = $this->bkash->verifiedPayloadFor($reference);
        } catch (FinancialException $e) {
            $reason = $e->contextValue('reason');
            $outcome = self::classify($e->errorCode(), is_string($reason) ? $reason : null);

            if ($outcome === self::CONFLICT) {
                Log::warning('bkash.settlement_poll.conflict', ['reference' => $reference, 'code' => $e->errorCode(), 'reason' => $reason]);
            }

            return ['reference' => $reference, 'outcome' => $outcome, 'detail' => $e->errorCode().(is_string($reason) ? ':'.$reason : '')];
        } catch (Throwable $e) {
            Log::error('bkash.settlement_poll.error', ['reference' => $reference, 'exception' => $e::class]);

            return ['reference' => $reference, 'outcome' => self::UNAVAILABLE, 'detail' => $e::class];
        }

        try {
            $result = $this->webhooks->processWebhookPayload($payload);
        } catch (Throwable $e) {
            Log::error('bkash.settlement_poll.apply_failed', ['reference' => $reference, 'exception' => $e::class]);

            return ['reference' => $reference, 'outcome' => self::UNAVAILABLE, 'detail' => $e::class];
        }

        return $this->describe($reference, $result);
    }

    /**
     * One pass over the waiting deposits. A failure on one deposit never stops the rest.
     *
     * @return array{enabled: bool, checked: int, counts: array<string, int>, results: list<array{reference: string, outcome: string, detail: ?string}>}
     */
    public function sweep(?int $limit = null, ?int $maxAgeMinutes = null): array
    {
        if (! $this->enabled()) {
            return ['enabled' => false, 'checked' => 0, 'counts' => [], 'results' => []];
        }

        $results = [];
        $counts = [];

        foreach ($this->candidates($limit, $maxAgeMinutes) as $reference) {
            $result = $this->settle($reference);
            $results[] = $result;
            $counts[$result['outcome']] = ($counts[$result['outcome']] ?? 0) + 1;
        }

        return ['enabled' => true, 'checked' => count($results), 'counts' => $counts, 'results' => $results];
    }

    /**
     * What a refusal from the verification means for the poll. Pure, so it can be tested without a database.
     */
    public static function classify(?string $code, ?string $reason): string
    {
        if ($code === 'bkash_settlement_original_unproven') {
            return self::SKIPPED;
        }

        return match ($reason) {
            'provider_query_unavailable' => self::WAITING,
            'original_checkout_not_found' => self::SKIPPED,
            'provider_facts_mismatch', 'original_checkout_mismatch', 'invalid_provider_amount', 'invalid_callback_identity' => self::CONFLICT,
            default => self::UNAVAILABLE,
        };
    }

    /** @return array{reference: string, outcome: string, detail: ?string} */
    private function describe(string $reference, PaymentProcessingResult $result): array
    {
        if ($result->replayed) {
            return ['reference' => $reference, 'outcome' => self::ALREADY_SETTLED, 'detail' => $result->actionTaken];
        }

        if ($result->success) {
            return ['reference' => $reference, 'outcome' => self::SETTLED, 'detail' => $result->actionTaken];
        }

        return ['reference' => $reference, 'outcome' => self::SKIPPED, 'detail' => $result->message ?? $result->actionTaken];
    }
}
