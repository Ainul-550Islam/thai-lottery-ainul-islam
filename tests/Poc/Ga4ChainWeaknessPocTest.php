<?php

declare(strict_types=1);

namespace Tests\Poc;

use App\Services\Analytics\ConversionEvent;
use App\Services\Analytics\Ga4MeasurementProtocol;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PoC tests for the GA4 server-side conversion chain. Each test asserts the SAFE property; a failure message
 * starts with "WEAKNESS CONFIRMED:". Run: vendor/bin/phpunit tests/Poc
 */
final class Ga4ChainWeaknessPocTest extends TestCase
{
    /**
     * Send one event while the network is REALLY unreachable and return what the application wrote to its log.
     *
     * The failure is produced by pointing Guzzle's proxy settings at a closed local port, so the exception text is
     * the one cURL/Guzzle produce on an outage (not one this test invented). Guzzle reads $_SERVER before getenv()
     * (GuzzleHttp\Utils::getenv), so BOTH are overridden; otherwise a proxy configured on the machine running the
     * test would decide what "failure" looks like.
     */
    private function logWrittenWhenGoogleIsUnreachable(string $secret): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'poc-p1-');
        Config::set('logging.default', 'poc_p1');
        Config::set('logging.channels.poc_p1', ['driver' => 'single', 'path' => $logFile, 'level' => 'debug']);
        Config::set('services.analytics.ga4_measurement_id', 'G-POC1234');
        Config::set('services.analytics.ga4_api_secret', $secret);

        $names = ['HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy', 'NO_PROXY', 'no_proxy'];
        $savedEnv = [];
        $savedServer = [];
        foreach ($names as $name) {
            $savedEnv[$name] = getenv($name);
            $savedServer[$name] = array_key_exists($name, $_SERVER) ? $_SERVER[$name] : null;
            unset($_SERVER[$name]);
            putenv($name);
        }
        foreach (['HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy'] as $name) {
            $_SERVER[$name] = 'http://127.0.0.1:9';
            putenv($name.'=http://127.0.0.1:9');
        }

        try {
            $sent = (new Ga4MeasurementProtocol)->send(
                ConversionEvent::make(ConversionEvent::DEPOSIT, ['value' => '10.00', 'currency' => 'THB']),
                ['client_id' => '111111111.222222222'],
            );
        } finally {
            foreach ($names as $name) {
                unset($_SERVER[$name]);
                if ($savedServer[$name] !== null) {
                    $_SERVER[$name] = $savedServer[$name];
                }
                putenv($savedEnv[$name] === false ? $name : $name.'='.$savedEnv[$name]);
            }
        }

        $log = (string) file_get_contents($logFile);
        @unlink($logFile);

        $this->assertFalse($sent, 'the request must fail (closed port) for this PoC to mean anything');
        $this->assertStringContainsString('analytics.ga4.unreachable', $log, 'the failure path was not exercised; log was: '.$log);

        return $log;
    }

    /**
     * P1 - target: Ga4MeasurementProtocol::send. The api_secret travels in the URL query string and the catch block
     * logs the exception message, which ends with the full request URL. Safe property: the secret never reaches the log.
     */
    #[Test]
    public function poc_p1_api_secret_never_reaches_the_log_when_google_is_unreachable(): void
    {
        $secret = 'SECRET_POC_123';
        $log = $this->logWrittenWhenGoogleIsUnreachable($secret);

        $this->assertStringNotContainsString(
            $secret,
            $log,
            "WEAKNESS CONFIRMED: the GA4 api_secret was written to the application log by the failure path:\n".$log
        );
    }

    /**
     * P1b - same probe with a secret that http_build_query percent-encodes, so the URL in the message holds the ENCODED
     * form. A redaction that only knows the raw value would pass P1 and still leak here.
     */
    #[Test]
    public function poc_p1b_a_percent_encoded_api_secret_is_not_logged_either(): void
    {
        $secret = 'S3cr3t+/=&x y%7E';
        $log = $this->logWrittenWhenGoogleIsUnreachable($secret);

        foreach ([$secret, rawurlencode($secret), urlencode($secret)] as $form) {
            $this->assertStringNotContainsString(
                $form,
                $log,
                "WEAKNESS CONFIRMED: the api_secret leaked in the form {$form}:\n".$log
            );
        }
        $this->assertStringContainsString('[redacted]', $log, 'the redaction marker is missing: '.$log);
    }

    /**
     * P2 - target: ConversionEvent::make / ALLOWED_PARAMS and the Measurement Protocol body. Probe: push every kind of
     * PII a careless caller could attach, plus PII-shaped values, and capture the body that would leave.
     * Safe property: only allowlisted keys leave, and nothing looks like an e-mail, a Thai mobile number, an IP, a password
     * or the api_secret.
     */
    #[Test]
    public function poc_p2_no_personal_data_leaves_in_the_measurement_protocol_body(): void
    {
        Config::set('services.analytics.ga4_measurement_id', 'G-POC1234');
        Config::set('services.analytics.ga4_api_secret', 'SECRET_POC_123');
        Http::fake(['https://www.google-analytics.com/*' => Http::response('', 204)]);

        $event = ConversionEvent::make(ConversionEvent::DEPOSIT, [
            'value' => '100.00',
            'currency' => 'THB',
            'method' => 'promptpay',
            'transaction_id' => 'PAY-ABCDEF0123456789',
            'player_ref' => 'hmac-of-player',
            'email' => 'somchai@example.com',
            'phone' => '0812345678',
            'name' => 'Somchai Jaidee',
            'ip' => '203.0.113.7',
            'password' => 'hunter2',
            'api_token' => 'tok_live_123',
            'bank_account' => 'ACCOUNT-NUMBER-PLACEHOLDER',
            'national_id' => '1234567890123',
        ]);

        (new Ga4MeasurementProtocol)->send($event, ['client_id' => '111111111.222222222']);

        $body = null;
        Http::assertSent(function ($request) use (&$body) {
            $body = $request->data();

            return true;
        });

        $this->assertIsArray($body, 'nothing was sent');
        $params = $body['events'][0]['params'] ?? [];
        $allowed = ['value', 'currency', 'transaction_id', 'method', 'lane', 'player_ref', 'engagement_time_msec', 'session_id'];
        $this->assertSame([], array_values(array_diff(array_keys($params), $allowed)), 'WEAKNESS CONFIRMED: non-allowlisted keys leave: '.json_encode($params));

        $flat = (string) json_encode($body, JSON_UNESCAPED_UNICODE);
        $this->assertDoesNotMatchRegularExpression('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $flat, 'WEAKNESS CONFIRMED: an e-mail address leaves in the body: '.$flat);
        $this->assertDoesNotMatchRegularExpression('/\b0[689]\d{8}\b/', $flat, 'WEAKNESS CONFIRMED: a Thai mobile number leaves in the body: '.$flat);
        $this->assertStringNotContainsString('203.0.113.7', $flat, 'WEAKNESS CONFIRMED: an IP address leaves in the body');
        $this->assertStringNotContainsString('hunter2', $flat, 'WEAKNESS CONFIRMED: a password leaves in the body');
        $this->assertStringNotContainsString('SECRET_POC_123', $flat, 'WEAKNESS CONFIRMED: the api_secret travels in the body');
    }
}
