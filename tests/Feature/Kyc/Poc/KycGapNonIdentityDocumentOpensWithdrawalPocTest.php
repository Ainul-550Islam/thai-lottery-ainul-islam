<?php

declare(strict_types=1);

namespace Tests\Feature\Kyc\Poc;

use App\Enums\Currency;
use App\Enums\KycDocumentType;
use App\Enums\KycStatus;
use App\Exceptions\FinancialException;
use App\Models\KycDocument;
use App\Models\User;
use App\Services\Compliance\WithdrawalKycGateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * GAP 1 (fixed): a verified document that is NOT an identity document must not open money-out.
 * Was red before the fix (kycStandingFor() and User::kycStatus() ignored document_type); green after.
 */
final class KycGapNonIdentityDocumentOpensWithdrawalPocTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: KycDocumentType}> */
    public static function nonIdentityTypes(): array
    {
        return [
            'proof of address only' => [KycDocumentType::ProofOfAddress],
            'selfie only' => [KycDocumentType::Selfie],
            'other only' => [KycDocumentType::Other],
        ];
    }

    #[DataProvider('nonIdentityTypes')]
    public function test_a_verified_non_identity_document_must_not_unlock_an_above_threshold_withdrawal(KycDocumentType $type): void
    {
        config(['finance.withdrawal.kyc_gate_enabled' => true, 'finance.withdrawal.kyc_gate_threshold' => '5000.00']);

        $user = User::factory()->create();
        KycDocument::factory()->verified()->create(['user_id' => $user->id, 'document_type' => $type]);

        try {
            app(WithdrawalKycGateService::class)->assertCanWithdraw($user, '40000.00', Currency::THB);
        } catch (FinancialException $e) {
            $this->assertSame('kyc_gate_withdrawal_denied', $e->errorCode());

            return;
        }

        $this->fail(sprintf('GAP: 40000.00 THB allowed with only a verified "%s" document.', $type->value));
    }

    #[DataProvider('nonIdentityTypes')]
    public function test_kyc_status_is_not_verified_by_a_non_identity_document(KycDocumentType $type): void
    {
        $user = User::factory()->create();
        KycDocument::factory()->verified()->create(['user_id' => $user->id, 'document_type' => $type]);

        $this->assertNotSame(KycStatus::Verified, $user->kycStatus(), 'User::kycStatus() feeds prize claims, payouts, conversions.');
    }

    public function test_a_pending_identity_document_stays_visible_behind_a_verified_proof_of_address(): void
    {
        $user = User::factory()->create();
        KycDocument::factory()->create(['user_id' => $user->id, 'document_type' => KycDocumentType::NationalId]); // pending
        KycDocument::factory()->verified()->create(['user_id' => $user->id, 'document_type' => KycDocumentType::ProofOfAddress]);

        $this->assertSame(KycStatus::Pending, $user->kycStatus());
    }

    public function test_control_a_verified_identity_document_does_unlock_it(): void
    {
        config(['finance.withdrawal.kyc_gate_enabled' => true, 'finance.withdrawal.kyc_gate_threshold' => '5000.00']);

        foreach ([KycDocumentType::NationalId, KycDocumentType::Passport, KycDocumentType::DrivingLicense] as $type) {
            $user = User::factory()->create();
            KycDocument::factory()->verified()->create(['user_id' => $user->id, 'document_type' => $type]);

            app(WithdrawalKycGateService::class)->assertCanWithdraw($user, '40000.00', Currency::THB);
            $this->assertSame(KycStatus::Verified, $user->kycStatus(), $type->value);
        }
    }
}
