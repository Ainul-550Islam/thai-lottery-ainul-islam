<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * The rules of a ticket share link, with no framework dependency (unit-testable with plain PHP).
 *
 * - a token is 256 random bits as 43 URL-safe characters (A-Z a-z 0-9 - _), nothing else is accepted on the public route;
 * - a link lives 1 to 30 days (the configured default when the player does not choose);
 * - a link is LIVE while it is not revoked and has not expired.
 */
final class TicketShareRules
{
    public const TOKEN_LENGTH = 43;

    public const MIN_TTL_DAYS = 1;

    public const MAX_TTL_DAYS = 30;

    public static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function isWellFormedToken(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) === 1;
    }

    /**
     * The lifetime in days: what the player asked for when that is a whole number inside the allowed range, otherwise the
     * default (itself kept inside the range).
     */
    public static function ttlDays(mixed $requested, int $default): int
    {
        $default = max(self::MIN_TTL_DAYS, min(self::MAX_TTL_DAYS, $default));

        if (is_string($requested) && preg_match('/^\d{1,3}$/D', $requested) === 1) {
            $requested = (int) $requested;
        }

        if (! is_int($requested) || $requested < self::MIN_TTL_DAYS || $requested > self::MAX_TTL_DAYS) {
            return $default;
        }

        return $requested;
    }

    public static function expiresAt(DateTimeImmutable $now, int $days): DateTimeImmutable
    {
        return $now->modify('+'.max(self::MIN_TTL_DAYS, min(self::MAX_TTL_DAYS, $days)).' days');
    }

    public static function isLive(?DateTimeInterface $revokedAt, ?DateTimeInterface $expiresAt, DateTimeInterface $now): bool
    {
        return $revokedAt === null && ($expiresAt === null || $expiresAt > $now);
    }
}
