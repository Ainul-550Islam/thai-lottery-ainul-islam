<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\AuditAction;
use App\Enums\PromptPayDepositMatchResult;
use App\Enums\RiskLevel;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class KasikornBankWebhookService
{
    public function __construct(private readonly PromptPayDepositMatcher $matcher) {}

    /**
     * @param array<string, mixed> $payload
     * @param string|null $rawBody the request body exactly as it arrived (added). When given, a signature made over
     *                             those bytes is accepted as well as one made over the re-encoded payload.
     */
    public function processWebhook(array $payload, string $signature, string $clientIp, ?string $timestamp = null, ?string $rawBody = null): array
    {
        $this->verify($payload, $signature, $timestamp, $clientIp, $rawBody);

        $eventType = strtolower(trim($this->scalar($payload['event_type'] ?? $payload['eventType'] ?? $payload['type'] ?? '')));
        if (! in_array($eventType, ['credit', 'payment.credit', 'payment.completed', 'deposit.completed', 'payment_success', 'promptpay.credit'], true)) {
            return $this->result(PromptPayDepositMatchResult::Unmatched, '', 'ignored');
        }

        $bankTransactionId = $this->firstScalar($payload, ['bank_txn_id', 'tx_id', 'transaction_no', 'transactionId']);
        $reference = $this->firstScalar($payload, ['bill_reference', 'reference', 'reference_1', 'ref1', 'billPaymentRef1']);
        $amount = $this->firstMoney($payload, ['amount', 'net_amount', 'paid_amount']);
        $currency = $this->firstScalar($payload, ['currency', 'currency_code']);
        $matched = $this->matcher->match('kbank', $reference, $amount, $currency, $bankTransactionId);

        return $this->result($matched, $bankTransactionId);
    }

    public function verifyRequest(Request $request): bool
    {
        $payload = $request->json()->all();
        if (! is_array($payload)) {
            return false;
        }

        try {
            $this->verify(
                $payload,
                (string) $request->header('X-KBANK-Signature', ''),
                $request->header('X-KBANK-Timestamp') ?? $request->header('X-Timestamp'),
                (string) $request->ip(),
                $request->getContent(),
            );

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array<string, mixed> $payload */
    private function verify(array $payload, string $signature, ?string $timestamp, string $clientIp, ?string $rawBody = null): void
    {
        $secret = trim((string) config('services.kbank.webhook_secret', ''));
        if ($secret === '') {
            Log::critical('KBank webhook refused: webhook secret is not configured.', ['client_ip' => $clientIp]);
            $this->auditRejected($payload, 'missing_webhook_secret', $clientIp);
            throw new RuntimeException('KBank webhook lane is not configured; notification refused.');
        }

        $rawContent = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $payloadTimestamp = $this->firstScalar($payload, ['timestamp', 'created', 'created_at']);
        $headerTimestamp = trim((string) $timestamp);
        $signedTimestamp = $payloadTimestamp !== '' ? $payloadTimestamp : $headerTimestamp;
        // A body timestamp is already covered by the body HMAC and takes
        // precedence over a conflicting header. For header-only providers the
        // signed content is "timestamp.raw-body"; an unsigned freshness header
        // can never make an old body acceptable.
        $signedContent = $payloadTimestamp === '' && $headerTimestamp !== ''
            ? $headerTimestamp.'.'.$rawContent
            : $rawContent;
        $provided = str_starts_with($signature, 'sha256=') ? substr($signature, 7) : $signature;
        $verified = $this->signatureMatches($provided, $signedContent, $secret);
        // (Added.) A bank signs the bytes it SENT. The check above signs json_encode() of the decoded
        // payload, which is only the same bytes when the body happens to round-trip exactly: a decimal
        // such as 1000.00 comes back as 1000.0, "ก" and "\/" escapes come back unescaped, a pretty-
        // printed body comes back compact, "{}" comes back "[]". Every such body failed here, so a
        // genuine, correctly signed notification was refused and the player's deposit never credited.
        // The same HMAC over the raw body is therefore also accepted. Nothing is weakened: both are the
        // same keyed HMAC-SHA256, and a forger without the secret can produce neither.
        if (! $verified && is_string($rawBody) && $rawBody !== '') {
            $signedRaw = $payloadTimestamp === '' && $headerTimestamp !== ''
                ? $headerTimestamp.'.'.$rawBody
                : $rawBody;
            $verified = $this->signatureMatches($provided, $signedRaw, $secret);
        }
        if (! $verified) {
            $this->auditRejected($payload, 'invalid_signature', $clientIp);
            throw new InvalidArgumentException('Invalid KBank signature.');
        }

        $eventTime = $this->timestamp($signedTimestamp);
        $tolerance = max(1, (int) config('payment.webhook.max_age_seconds', 300));
        if ($eventTime === null || abs(time() - $eventTime) > $tolerance) {
            $this->auditRejected($payload, 'invalid_or_expired_timestamp', $clientIp);
            throw new InvalidArgumentException('Invalid or expired KBank webhook timestamp.');
        }
    }

    /** @param array<string, mixed> $payload @param list<string> $keys */
    private function firstScalar(array $payload, array $keys): string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload)) {
                return $this->scalar($payload[$key]);
            }
        }

        return '';
    }

    /** @param array<string, mixed> $payload @param list<string> $keys */
    private function firstMoney(array $payload, array $keys): string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload)) {
                $value = $payload[$key];

                if (is_float($value)) {
                    // (Added.) JSON decimals such as 1000.00 decode to a float, which used to become ''
                    // and made a valid credit match nothing.
                    return $this->decimalFromFloat($value);
                }

                return is_string($value) || is_int($value) ? (string) $value : '';
            }
        }

        return '';
    }

    /**
     * (Added.) A decoded JSON decimal as a two-place string, or '' when it cannot be one safely:
     * not finite, negative, absurdly large, or carrying more than two decimal places (a value that is
     * not a whole number of satang is ambiguous, and an ambiguous amount must not be matched).
     */
    private function decimalFromFloat(float $value): string
    {
        if (! is_finite($value) || $value < 0.0 || $value >= 1.0E12) {
            return '';
        }

        $satang = round($value * 100);
        if (abs($value * 100 - $satang) > 1.0E-6) {
            return '';
        }

        return number_format($satang / 100, 2, '.', '');
    }

    /**
     * (Added.) Whether $provided is the HMAC-SHA256 of $content under $secret, written as hex (either case)
     * or base64 - the two encodings providers use for the same value.
     */
    private function signatureMatches(string $provided, string $content, string $secret): bool
    {
        if ($provided === '') {
            return false;
        }

        $binary = hash_hmac('sha256', $content, $secret, true);

        return hash_equals(bin2hex($binary), strtolower($provided))
            || hash_equals(base64_encode($binary), $provided);
    }

    private function scalar(mixed $value): string
    {
        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    private function timestamp(?string $value): ?int
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }

        $parsed = strtotime($value);

        return $parsed === false ? null : $parsed;
    }

    /** @param array<string, mixed> $payload */
    private function auditRejected(array $payload, string $reason, string $clientIp): void
    {
        $audit = new AuditLog;
        $audit->fill([
            'user_id' => null,
            'action' => AuditAction::SecurityAlert,
            'risk_level' => RiskLevel::High,
            'auditable_type' => null,
            'auditable_id' => null,
            'description' => 'A bank deposit notification was rejected before deposit matching.',
            'ip_address' => $clientIp,
            'metadata' => [
                'bank' => 'kbank',
                'reason' => $reason,
                'payload_sha256' => hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
            ],
        ]);
        $audit->save();
    }

    private function result(PromptPayDepositMatchResult $result, string $transactionId, ?string $status = null): array
    {
        $value = $status ?? $result->value;

        return [
            'success' => true,
            'status' => strtoupper($value),
            'result' => $value,
            'transaction_id' => $transactionId,
            'trans_ref' => $transactionId,
            'credited' => $result === PromptPayDepositMatchResult::Credited,
        ];
    }
}
