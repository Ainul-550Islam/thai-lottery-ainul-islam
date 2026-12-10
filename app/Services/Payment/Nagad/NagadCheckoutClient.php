<?php

declare(strict_types=1);

namespace App\Services\Payment\Nagad;

use Illuminate\Support\Facades\Http;

/**
 * The Nagad merchant checkout protocol (API v-0.2.0), server to server:
 *
 *   initialize  POST {base}/check-out/initialize/{merchantId}/{orderId}
 *               sensitiveData = RSA(PKCS#1 v1.5, Nagad PG public key) of {merchantId, datetime, orderId, challenge}
 *               signature     = RSA-SHA256, merchant private key, over that plain JSON
 *               answer        = sensitiveData encrypted to the MERCHANT public key {paymentReferenceId, challenge} + PG signature
 *   complete    POST {base}/check-out/complete/{paymentReferenceId}   (same envelope: merchantId, orderId, currencyCode 050, amount, challenge)
 *               answer        = {status: Success, callBackUrl}: where the customer's browser goes to pay
 *   verify      GET  {base}/verify/payment/{paymentReferenceId}       (what Nagad itself says about the payment)
 *
 * Every answer that carries a PG signature is verified against the PG public key; an answer that cannot be decrypted or
 * whose signature does not verify is rejected. Keys: the merchant private key and the Nagad PG public key, PEM or the bare
 * base64 DER Nagad hands out (PKCS#8 private / SubjectPublicKeyInfo public). Nothing here logs a key or a plaintext body.
 */
final class NagadCheckoutClient
{
    private const API_VERSION = 'v-0.2.0';

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $merchantId,
        private readonly string $merchantPrivateKey,
        private readonly string $pgPublicKey,
        private readonly string $clientType = 'PC_WEB',
    ) {
    }

    /**
     * @return array{paymentReferenceId: string, challenge: string}
     */
    public function initialize(string $orderId, string $clientIp): array
    {
        $datetime = now('Asia/Dhaka')->format('YmdHis');
        $plain = $this->json(['merchantId' => $this->merchantId, 'datetime' => $datetime, 'orderId' => $orderId, 'challenge' => bin2hex(random_bytes(20))]);

        $answer = $this->post('/check-out/initialize/'.rawurlencode($this->merchantId).'/'.rawurlencode($orderId), [
            'dateTime' => $datetime,
            'sensitiveData' => $this->encrypt($plain),
            'signature' => $this->sign($plain),
        ], $clientIp);

        $data = $this->openAnswer($answer);
        $reference = (string) ($data['paymentReferenceId'] ?? '');
        $challenge = (string) ($data['challenge'] ?? '');
        if ($reference === '' || $challenge === '') {
            throw new NagadCheckoutException('initialize_answer_incomplete');
        }

        return ['paymentReferenceId' => $reference, 'challenge' => $challenge];
    }

    /**
     * @param  array<string, string>  $additionalMerchantInfo
     * @return array{callBackUrl: string}
     */
    public function complete(string $paymentReferenceId, string $orderId, string $amount, string $challenge, string $callbackUrl, string $clientIp, array $additionalMerchantInfo = []): array
    {
        if (preg_match('/^\d+\.\d{2}$/', $amount) !== 1) {
            throw new NagadCheckoutException('amount_format');
        }

        $plain = $this->json(['merchantId' => $this->merchantId, 'orderId' => $orderId, 'currencyCode' => '050', 'amount' => $amount, 'challenge' => $challenge]);
        $answer = $this->post('/check-out/complete/'.rawurlencode($paymentReferenceId), [
            'sensitiveData' => $this->encrypt($plain),
            'signature' => $this->sign($plain),
            'merchantCallbackURL' => $callbackUrl,
            'additionalMerchantInfo' => (object) $additionalMerchantInfo,
        ], $clientIp);

        $url = (string) ($answer['callBackUrl'] ?? '');
        if (($answer['status'] ?? null) !== 'Success' || $url === '' || ! preg_match('#^https?://#i', $url)) {
            throw new NagadCheckoutException('complete_refused');
        }

        return ['callBackUrl' => $url];
    }

    /**
     * What Nagad reports for the payment. The caller compares every field it relies on.
     *
     * @return array<string, mixed>
     */
    public function verify(string $paymentReferenceId): array
    {
        $response = Http::withHeaders($this->headers('127.0.0.1'))->acceptJson()->timeout(15)->get($this->baseUrl.'/verify/payment/'.rawurlencode($paymentReferenceId));
        $body = $response->json();
        if (! $response->successful() || ! is_array($body)) {
            throw new NagadCheckoutException('verify_unavailable');
        }

        return $body;
    }

    // ------------------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function post(string $path, array $body, string $clientIp): array
    {
        $response = Http::withHeaders($this->headers($clientIp))->acceptJson()->asJson()->timeout(20)->post($this->baseUrl.$path, $body);
        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            throw new NagadCheckoutException('http_'.$response->status());
        }

        return $json;
    }

    /** @return array<string, string> */
    private function headers(string $clientIp): array
    {
        return ['X-KM-Api-Version' => self::API_VERSION, 'X-KM-IP-V4' => $clientIp, 'X-KM-Client-Type' => $this->clientType];
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    private function openAnswer(array $answer): array
    {
        $cipher = (string) ($answer['sensitiveData'] ?? '');
        if ($cipher === '') {
            throw new NagadCheckoutException('answer_without_sensitive_data', 'Nagad refused: '.substr((string) ($answer['reason'] ?? $answer['message'] ?? 'no detail'), 0, 120));
        }

        // The PG signs every initialize answer. An unsigned answer is refused, and so is one that does not verify: with OpenSSL 3.2+
        // a ciphertext made for another key decrypts to pseudo-random bytes (implicit rejection) instead of failing, and only this
        // signature check proves the plaintext is the PG's.
        $signature = (string) ($answer['signature'] ?? '');
        if ($signature === '') {
            throw new NagadCheckoutException('answer_unsigned');
        }

        $plain = $this->decrypt($cipher);
        if (! $this->verifyPg($plain, $signature)) {
            throw new NagadCheckoutException('answer_signature_invalid');
        }

        $data = json_decode($plain, true);
        if (! is_array($data)) {
            throw new NagadCheckoutException('answer_not_json');
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function encrypt(string $plain): string
    {
        $key = openssl_pkey_get_public(self::pem($this->pgPublicKey, 'PUBLIC KEY'));
        if ($key === false || ! openssl_public_encrypt($plain, $out, $key, OPENSSL_PKCS1_PADDING)) {
            throw new NagadCheckoutException('encrypt_failed');
        }

        return base64_encode($out);
    }

    private function decrypt(string $cipherBase64): string
    {
        $key = openssl_pkey_get_private(self::pem($this->merchantPrivateKey, 'PRIVATE KEY'));
        $raw = base64_decode($cipherBase64, true);
        if ($key === false || $raw === false || ! openssl_private_decrypt($raw, $plain, $key, OPENSSL_PKCS1_PADDING)) {
            throw new NagadCheckoutException('decrypt_failed');
        }

        return $plain;
    }

    private function sign(string $plain): string
    {
        $key = openssl_pkey_get_private(self::pem($this->merchantPrivateKey, 'PRIVATE KEY'));
        if ($key === false || ! openssl_sign($plain, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new NagadCheckoutException('sign_failed');
        }

        return base64_encode($signature);
    }

    private function verifyPg(string $plain, string $signatureBase64): bool
    {
        $key = openssl_pkey_get_public(self::pem($this->pgPublicKey, 'PUBLIC KEY'));
        $raw = base64_decode($signatureBase64, true);

        return $key !== false && $raw !== false && openssl_verify($plain, $raw, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    private static function pem(string $key, string $label): string
    {
        if (str_contains($key, '-----BEGIN')) {
            return $key;
        }

        return "-----BEGIN {$label}-----\n".chunk_split((string) preg_replace('/\s+/', '', $key), 64, "\n")."-----END {$label}-----\n";
    }
}
