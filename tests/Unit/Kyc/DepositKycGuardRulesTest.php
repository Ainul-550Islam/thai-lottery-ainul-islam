<?php

declare(strict_types=1);

namespace Tests\Unit\Kyc;

use App\Services\Finance\DepositKycGuard;
use PHPUnit\Framework\TestCase;

/** Pure rules of the unverified-member deposit ceiling (no framework, no database). */
final class DepositKycGuardRulesTest extends TestCase
{
    public function test_limit_default_configured_off_and_garbage(): void
    {
        $this->assertSame('5000.00', DepositKycGuard::limitFrom(null));
        $this->assertSame('3000.00', DepositKycGuard::limitFrom('3000'));
        $this->assertSame('2500.50', DepositKycGuard::limitFrom('2500.5'));
        $this->assertSame('7000.00', DepositKycGuard::limitFrom(7000));
        $this->assertNull(DepositKycGuard::limitFrom('0'));
        $this->assertNull(DepositKycGuard::limitFrom('0.00'));
        $this->assertNull(DepositKycGuard::limitFrom(0));
        $this->assertSame('5000.00', DepositKycGuard::limitFrom('abc'));
        $this->assertSame('5000.00', DepositKycGuard::limitFrom('-100'));
        $this->assertSame('5000.00', DepositKycGuard::limitFrom(''));
        $this->assertSame('5000.00', DepositKycGuard::limitFrom(12.5));
    }

    public function test_equal_to_the_limit_is_allowed_one_satang_over_is_not(): void
    {
        $this->assertTrue(DepositKycGuard::withinLimit('0.00', '5000.00', '5000.00'));
        $this->assertTrue(DepositKycGuard::withinLimit('3000.00', '2000.00', '5000.00'));
        $this->assertFalse(DepositKycGuard::withinLimit('3000.00', '2000.01', '5000.00'));
        $this->assertFalse(DepositKycGuard::withinLimit('0.00', '5000.01', '5000.00'));
        $this->assertTrue(DepositKycGuard::withinLimit('4999.99', '0.01', '5000.00'));
    }
}
