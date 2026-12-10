<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Models\AuditLog;
use App\Services\Payment\KasikornBankWebhookService;
use App\Services\Payment\ScbOpenApiWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * KBank and SCB webhook verification after the raw-body change.
 *
 * Both services carry the same verification code, so every test runs against both. Signatures are built here
 * with hash_hmac, the same way a bank would, never by calling the service's own helpers.
 * A rejected request writes an audit row, so the database is migrated for this class.
 */
final class BankWebhookRawBodySignatureTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'unit-test-webhook-secret';

    /** @return array<string, array{0: class-string, 1: string, 2: string}> class, config key, header prefix */
    public static function banks(): array
    {
        return [
            'kbank' => [KasikornBankWebhookService::class, 'services.kbank.webhook_secret', 'X-KBANK'],
            'scb' => [ScbOpenApiWebhookService::class, 'services.scb.webhook_secret', 'X-SCB'],
        ];
    }

    private function service(string $class, string $configKey, ?string $secret = self::SECRET): object
    {
        config([$configKey => $secret, 'payment.webhook.max_age_seconds' => 300]);

        // The matcher is final, so it cannot be mocked: let the container build the real service.
        // Nothing here reaches the matcher, because every request is refused or ignored before matching.
        return app($class);
    }

    private function request(string $headerPrefix, string $rawBody, ?string $signature, ?string $headerTimestamp = null): Request
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '203.0.113.9'];
        $key = 'HTTP_'.str_replace('-', '_', $headerPrefix);
        if ($signature !== null) {
            $server[$key.'_SIGNATURE'] = $signature;
        }
        if ($headerTimestamp !== null) {
            $server[$key.'_TIMESTAMP'] = $headerTimestamp;
        }

        return Request::create('/webhooks/bank', 'POST', [], [], [], $server, $rawBody);
    }

    private function hex(string $content, string $secret = self::SECRET): string
    {
        return hash_hmac('sha256', $content, $secret);
    }

    /** A body that does NOT survive decode + re-encode unchanged: spaces, a float 1000.00 and an escaped slash. */
    private function awkwardBody(?int $timestamp = null): string
    {
        $ts = (string) ($timestamp ?? time());

        return '{ "event_type": "credit", "amount": 1000.00, "reference": "REF\/1", "timestamp": "'.$ts.'" }';
    }

    #[Test]
    #[DataProvider('banks')]
    public function a_signature_over_the_raw_body_is_accepted_even_when_the_body_does_not_round_trip(string $class, string $configKey, string $prefix): void
    {
        $raw = $this->awkwardBody();
        $this->assertNotSame($raw, json_encode(json_decode($raw, true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'the fixture must not round-trip, or this test proves nothing');

        $ok = $this->service($class, $configKey)->verifyRequest($this->request($prefix, $raw, $this->hex($raw)));

        $this->assertTrue($ok);
    }

    #[Test]
    #[DataProvider('banks')]
    public function a_signature_over_the_re_encoded_payload_is_still_accepted(string $class, string $configKey, string $prefix): void
    {
        $payload = ['event_type' => 'credit', 'amount' => '1000.00', 'reference' => 'REF-1', 'timestamp' => (string) time()];
        $compact = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $sent = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $ok = $this->service($class, $configKey)->verifyRequest($this->request($prefix, $sent, $this->hex($compact)));

        $this->assertTrue($ok);
    }

    /** @return array<string, array{0: callable(string): string}> */
    public static function encodings(): array
    {
        $secret = self::SECRET;

        return [
            'lower-case hex' => [fn (string $c): string => hash_hmac('sha256', $c, $secret)],
            'upper-case hex' => [fn (string $c): string => strtoupper(hash_hmac('sha256', $c, $secret))],
            'base64' => [fn (string $c): string => base64_encode(hash_hmac('sha256', $c, $secret, true))],
            'sha256= prefix' => [fn (string $c): string => 'sha256='.hash_hmac('sha256', $c, $secret)],
        ];
    }

    #[Test]
    #[DataProvider('banks')]
    public function the_signature_may_be_hex_in_either_case_base64_or_prefixed(string $class, string $configKey, string $prefix): void
    {
        $raw = $this->awkwardBody();
        $service = $this->service($class, $configKey);

        foreach (self::encodings() as $name => [$encode]) {
            $this->assertTrue($service->verifyRequest($this->request($prefix, $raw, $encode($raw))), $name);
        }
    }

    #[Test]
    #[DataProvider('banks')]
    public function a_signature_made_with_another_secret_is_refused_and_audited(string $class, string $configKey, string $prefix): void
    {
        $raw = $this->awkwardBody();
        $before = AuditLog::query()->count();

        $ok = $this->service($class, $configKey)->verifyRequest($this->request($prefix, $raw, $this->hex($raw, 'not-the-secret')));

        $this->assertFalse($ok);
        $this->assertSame($before + 1, AuditLog::query()->count(), 'a refused notification leaves one audit row');
    }

    #[Test]
    #[DataProvider('banks')]
    public function a_signature_for_a_different_body_is_refused(string $class, string $configKey, string $prefix): void
    {
        $raw = $this->awkwardBody();
        $tampered = str_replace('1000.00', '9000.00', $raw);

        $this->assertFalse($this->service($class, $configKey)->verifyRequest($this->request($prefix, $tampered, $this->hex($raw))));
    }

    #[Test]
    #[DataProvider('banks')]
    public function a_missing_or_empty_signature_is_refused(string $class, string $configKey, string $prefix): void
    {
        $raw = $this->awkwardBody();
        $service = $this->service($class, $configKey);

        $this->assertFalse($service->verifyRequest($this->request($prefix, $raw, null)));
        $this->assertFalse($service->verifyRequest($this->request($prefix, $raw, '')));
        $this->assertFalse($service->verifyRequest($this->request($prefix, $raw, 'sha256=')));
    }

    #[Test]
    #[DataProvider('banks')]
    public function a_correctly_signed_but_old_notification_is_refused(string $class, string $configKey, string $prefix): void
    {
        $raw = $this->awkwardBody(time() - 100000);

        $this->assertFalse($this->service($class, $configKey)->verifyRequest($this->request($prefix, $raw, $this->hex($raw))));
    }

    #[Test]
    #[DataProvider('banks')]
    public function with_the_time_only_in_a_header_the_signature_must_cover_time_dot_body(string $class, string $configKey, string $prefix): void
    {
        $raw = '{ "event_type": "credit", "amount": 1000.00, "reference": "REF-1" }';
        $ts = (string) time();
        $service = $this->service($class, $configKey);

        $this->assertTrue($service->verifyRequest($this->request($prefix, $raw, $this->hex($ts.'.'.$raw), $ts)), 'signed over "timestamp.body"');
        $this->assertFalse($service->verifyRequest($this->request($prefix, $raw, $this->hex($raw), $ts)), 'a body signature alone must not make an unsigned header time acceptable');
    }

    #[Test]
    #[DataProvider('banks')]
    public function without_a_configured_secret_nothing_is_accepted(string $class, string $configKey, string $prefix): void
    {
        $raw = $this->awkwardBody();

        foreach ([null, '', '   '] as $secret) {
            $service = $this->service($class, $configKey, $secret);
            $this->assertFalse($service->verifyRequest($this->request($prefix, $raw, $this->hex($raw, ''))), var_export($secret, true));
        }
    }

    #[Test]
    #[DataProvider('banks')]
    public function a_decimal_amount_in_the_body_is_read_as_a_two_place_string(string $class, string $configKey): void
    {
        $service = app($class);
        $method = new ReflectionMethod($service, 'firstMoney');
        $payload = json_decode('{ "amount": 1000.00 }', true);

        $this->assertIsFloat($payload['amount'], 'a JSON decimal decodes to a float, which used to be read as nothing');
        $this->assertSame('1000.00', $method->invoke($service, $payload, ['amount']));
        $this->assertSame('1000', $method->invoke($service, ['amount' => 1000], ['amount']));
        $this->assertSame('1000.50', $method->invoke($service, ['amount' => '1000.50'], ['amount']));
        $this->assertSame('', $method->invoke($service, ['amount' => 12.345], ['amount']), 'an amount that is not whole satang must not be matched');
    }

    /** @return array<string, array{0: float, 1: string}> */
    public static function floats(): array
    {
        return [
            'whole' => [1000.0, '1000.00'],
            'zero' => [0.0, '0.00'],
            'two places' => [12.34, '12.34'],
            'one place' => [0.1, '0.10'],
            'float noise from addition' => [0.1 + 0.2, '0.30'],
            'three places is ambiguous' => [12.345, ''],
            'half a satang is ambiguous' => [1.005, ''],
            'negative' => [-1.0, ''],
            'not a number' => [NAN, ''],
            'infinite' => [INF, ''],
            'a trillion or more' => [1.0E12, ''],
        ];
    }

    #[Test]
    #[DataProvider('floats')]
    public function a_decoded_decimal_becomes_a_two_place_string_or_nothing_when_it_cannot_be_exact(float $value, string $expected): void
    {
        foreach (self::banks() as [$class]) {
            $service = app($class);
            $method = new ReflectionMethod($service, 'decimalFromFloat');

            $this->assertSame($expected, $method->invoke($service, $value), $class);
        }
    }
}
