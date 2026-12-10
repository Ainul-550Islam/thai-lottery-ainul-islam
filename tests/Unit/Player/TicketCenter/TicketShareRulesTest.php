<?php

declare(strict_types=1);

namespace Tests\Unit\Player\TicketCenter;

use App\Services\Player\TicketCenter\TicketShareRules;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class TicketShareRulesTest extends TestCase
{
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('Asia/Bangkok'));
    }

    public function test_a_token_is_43_url_safe_characters_and_never_repeats(): void
    {
        $seen = [];

        for ($i = 0; $i < 2000; $i++) {
            $t = TicketShareRules::newToken();

            $this->assertSame(TicketShareRules::TOKEN_LENGTH, strlen($t));
            $this->assertSame(1, preg_match('/^[A-Za-z0-9_-]{43}$/D', $t), $t);
            $seen[$t] = true;
        }

        $this->assertCount(2000, $seen);
    }

    public function test_only_well_formed_tokens_are_accepted(): void
    {
        $good = TicketShareRules::newToken();

        $this->assertTrue(TicketShareRules::isWellFormedToken($good));
        $this->assertTrue(TicketShareRules::isWellFormedToken(str_repeat('a', 43)));
        $this->assertTrue(TicketShareRules::isWellFormedToken(str_repeat('-', 43)));

        foreach ([
            '', 'short', substr($good, 0, 42), $good.'a', $good."\n", ' '.substr($good, 1), substr($good, 0, 42).'+', substr($good, 0, 42).'/',
            substr($good, 0, 42).'=', substr($good, 0, 42).'.', substr($good, 0, 42).'é', null, 43, [$good], false,
        ] as $bad) {
            $this->assertFalse(TicketShareRules::isWellFormedToken($bad), var_export($bad, true));
        }
    }

    public function test_the_lifetime_is_what_the_player_asked_inside_the_allowed_range_otherwise_the_default(): void
    {
        $this->assertSame(7, TicketShareRules::ttlDays(null, 7));
        $this->assertSame(7, TicketShareRules::ttlDays('', 7));
        $this->assertSame(3, TicketShareRules::ttlDays(3, 7));
        $this->assertSame(1, TicketShareRules::ttlDays(1, 7));
        $this->assertSame(30, TicketShareRules::ttlDays(30, 7));
        $this->assertSame(5, TicketShareRules::ttlDays('5', 7));
        $this->assertSame(5, TicketShareRules::ttlDays('005', 7));

        foreach ([0, -1, 31, 365, 'abc', '5.5', '-3', 5.0, 2.5, true, [], '1000'] as $bad) {
            $this->assertSame(7, TicketShareRules::ttlDays($bad, 7), var_export($bad, true));
        }
    }

    public function test_a_configured_default_outside_the_range_is_kept_inside_it(): void
    {
        $this->assertSame(30, TicketShareRules::ttlDays(null, 500));
        $this->assertSame(1, TicketShareRules::ttlDays(null, 0));
        $this->assertSame(1, TicketShareRules::ttlDays(null, -4));
    }

    public function test_expiry_is_whole_days_after_now_and_never_outside_the_range(): void
    {
        $this->assertSame('2026-12-15 10:00:00', TicketShareRules::expiresAt($this->now(), 7)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 10:00:00', TicketShareRules::expiresAt($this->now(), 1)->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-07 10:00:00', TicketShareRules::expiresAt($this->now(), 30)->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-07 10:00:00', TicketShareRules::expiresAt($this->now(), 999)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 10:00:00', TicketShareRules::expiresAt($this->now(), 0)->format('Y-m-d H:i:s'));
        $this->assertSame('Asia/Bangkok', TicketShareRules::expiresAt($this->now(), 7)->getTimezone()->getName());
    }

    public function test_a_link_is_live_until_it_is_revoked_or_expires(): void
    {
        $now = $this->now();
        $future = $now->modify('+1 second');
        $past = $now->modify('-1 second');

        $this->assertTrue(TicketShareRules::isLive(null, null, $now), 'no expiry, not revoked');
        $this->assertTrue(TicketShareRules::isLive(null, $future, $now), 'one second left');
        $this->assertFalse(TicketShareRules::isLive(null, $now, $now), 'expires exactly now: not live');
        $this->assertFalse(TicketShareRules::isLive(null, $past, $now), 'expired');
        $this->assertFalse(TicketShareRules::isLive($past, $future, $now), 'revoked wins over a future expiry');
        $this->assertFalse(TicketShareRules::isLive($now, null, $now), 'revoked');
    }
}
