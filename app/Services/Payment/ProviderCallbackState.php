<?php

declare(strict_types=1);

namespace App\Services\Payment;

/**
 * A signed, expiring "state" token carried in a provider return URL.
 *
 * bKash and Nagad send the customer's browser back to the callback URL the merchant supplied when it created the payment.
 * That return carries no signature, so it cannot be trusted by itself. This token is what authenticates it: it is minted
 * server-side for ONE deposit when the checkout is created (HMAC-SHA256 with a key derived from the application key) and
 * the browser can only hand it back unchanged. A callback without a valid, unexpired token for the right gateway is
 * refused before any provider call is made. The token proves "this return belongs to a checkout this application started";
 * whether the money arrived is still decided only by the provider, queried server-to-server.
 */
final class ProviderCallbackState
{
    private const DEFAULT_TTL_SECONDS = 7200;

    public static function issue(string $gateway, string $reference, int $depositId, int $userId, ?int $ttlSeconds = null): string
    {
        $ttl = $ttlSeconds ?? max(60, (int) config('payment.callback.state_ttl_seconds', self::DEFAULT_TTL_SECONDS));
        $body = self::b64(json_encode([
            'g' => strtolower($gateway),
            'r' => $reference,
            'd' => $depositId,
            'u' => $userId,
            'x' => time() + $ttl,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $body.'.'.self::b64(hash_hmac('sha256', $body, self::key(), true));
    }

    /**
     * @return array{reference: string, deposit_id: int, user_id: int}|null null for any malformed, forged, expired or foreign-gateway token
     */
    public static function verify(string $gateway, string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        if (! hash_equals(self::b64(hash_hmac('sha256', $parts[0], self::key(), true)), $parts[1])) {
            return null;
        }

        $raw = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $claims = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($claims)
            || ($claims['g'] ?? null) !== strtolower($gateway)
            || ! is_string($claims['r'] ?? null) || $claims['r'] === ''
            || ! is_int($claims['d'] ?? null) || ! is_int($claims['u'] ?? null) || ! is_int($claims['x'] ?? null)
            || $claims['x'] < time()) {
            return null;
        }

        return ['reference' => $claims['r'], 'deposit_id' => $claims['d'], 'user_id' => $claims['u']];
    }

    private static function key(): string
    {
        $appKey = (string) config('app.key');
        if ($appKey === '') {
            throw new \RuntimeException('APP_KEY is not set; a provider callback cannot be authenticated.');
        }

        return hash('sha256', 'provider-callback-state|'.$appKey, true);
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
