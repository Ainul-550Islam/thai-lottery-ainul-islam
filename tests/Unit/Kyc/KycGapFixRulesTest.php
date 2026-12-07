<?php

declare(strict_types=1);

namespace Tests\Unit\Kyc;

use App\Enums\KycDocumentType;
use App\Services\Compliance\KycIdentityEvidence;
use App\Services\Compliance\WithdrawalKycCumulativeGate;
use App\Services\Finance\WithdrawalVelocityGuard;
use PHPUnit\Framework\TestCase;

/** Pure rules behind the three KYC-gap fixes (no framework, no database). */
final class KycGapFixRulesTest extends TestCase
{
    public function test_identity_types_are_exactly_the_three_primary_documents(): void
    {
        $this->assertSame(['national_id', 'passport', 'driving_license'], KycIdentityEvidence::types());
    }

    public function test_only_primary_identity_documents_are_identity_evidence(): void
    {
        $this->assertTrue(KycIdentityEvidence::isIdentity(KycDocumentType::NationalId));
        $this->assertTrue(KycIdentityEvidence::isIdentity(KycDocumentType::Passport));
        $this->assertTrue(KycIdentityEvidence::isIdentity('driving_license'));
        $this->assertFalse(KycIdentityEvidence::isIdentity(KycDocumentType::ProofOfAddress));
        $this->assertFalse(KycIdentityEvidence::isIdentity(KycDocumentType::Selfie));
        $this->assertFalse(KycIdentityEvidence::isIdentity(KycDocumentType::Other));
        $this->assertFalse(KycIdentityEvidence::isIdentity('proof_of_address'));
        $this->assertFalse(KycIdentityEvidence::isIdentity('nonsense'));
        $this->assertFalse(KycIdentityEvidence::isIdentity(null));
    }

    public function test_every_document_type_is_either_identity_or_not_never_missing_from_the_list(): void
    {
        foreach (KycDocumentType::cases() as $case) {
            $this->assertSame($case->isPrimaryIdentityDocument(), in_array($case->value, KycIdentityEvidence::types(), true), $case->value);
        }
    }

    public function test_threshold_is_crossed_by_the_total_not_by_one_request(): void
    {
        $this->assertFalse(WithdrawalKycCumulativeGate::crossesThreshold('0.00', '4999.99', '5000.00'));
        $this->assertTrue(WithdrawalKycCumulativeGate::crossesThreshold('4999.99', '1000.00', '5000.00'));
        $this->assertTrue(WithdrawalKycCumulativeGate::crossesThreshold('4999.99', '0.01', '5000.00')); // exactly the threshold
        $this->assertFalse(WithdrawalKycCumulativeGate::crossesThreshold('2000.00', '2999.99', '5000.00'));
        $this->assertTrue(WithdrawalKycCumulativeGate::crossesThreshold('2000.00', '3000.00', '5000.00'));
        $this->assertTrue(WithdrawalKycCumulativeGate::crossesThreshold('0', '0', '0.00')); // a broken (0.00) threshold needs evidence for everything
    }

    public function test_window_days_default_explicit_and_strict_on_garbage(): void
    {
        $this->assertSame(30, WithdrawalKycCumulativeGate::windowDaysFrom(null));
        $this->assertSame(7, WithdrawalKycCumulativeGate::windowDaysFrom(7));
        $this->assertSame(7, WithdrawalKycCumulativeGate::windowDaysFrom('7'));
        $this->assertSame(0, WithdrawalKycCumulativeGate::windowDaysFrom(0));
        $this->assertSame(0, WithdrawalKycCumulativeGate::windowDaysFrom(-5));
        $this->assertSame(0, WithdrawalKycCumulativeGate::windowDaysFrom('abc'));
        $this->assertSame(0, WithdrawalKycCumulativeGate::windowDaysFrom(7.5));
    }

    public function test_daily_limit_default_explicit_zero_and_garbage(): void
    {
        $this->assertSame(3, WithdrawalVelocityGuard::dailyLimitFrom(null));
        $this->assertSame(3, WithdrawalVelocityGuard::dailyLimitFrom(3));
        $this->assertSame(5, WithdrawalVelocityGuard::dailyLimitFrom('5'));
        $this->assertNull(WithdrawalVelocityGuard::dailyLimitFrom(0));
        $this->assertNull(WithdrawalVelocityGuard::dailyLimitFrom('0'));
        $this->assertSame(3, WithdrawalVelocityGuard::dailyLimitFrom(-1));
        $this->assertSame(3, WithdrawalVelocityGuard::dailyLimitFrom('many'));
        $this->assertSame(3, WithdrawalVelocityGuard::dailyLimitFrom(2.5));
    }
}
