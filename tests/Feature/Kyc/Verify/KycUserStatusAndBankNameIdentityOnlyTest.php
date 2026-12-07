<?php

declare(strict_types=1);

namespace Tests\Feature\Kyc\Verify;

use App\Enums\KycDocumentType;
use App\Enums\KycStatus;
use App\Models\KycDocument;
use App\Models\User;
use App\Services\Account\MemberBankAccountService;
use App\Services\Security\KycVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Same rule as the withdrawal gate, in the three other places that decided "verified" from any document:
 *   - Security\KycVerificationService::reviewDocument() wrote the reviewed document's verdict into users.kyc_status;
 *   - MemberBankAccountService took the legal name (for account-name matching) from ANY verified document;
 *   - users.kyc_status rows already polluted by the first point (kyc:resync-user-status repairs them).
 */
final class KycUserStatusAndBankNameIdentityOnlyTest extends TestCase
{
    use RefreshDatabase;

    private function review(KycDocument $document, bool $approved): void
    {
        $reviewer = User::factory()->create();
        app(KycVerificationService::class)->reviewDocument($document, $reviewer, $approved, $approved ? null : 'unclear');
    }

    public function test_approving_a_proof_of_address_does_not_make_the_account_verified(): void
    {
        $user = User::factory()->create();
        $doc = KycDocument::factory()->create(['user_id' => $user->id, 'document_type' => KycDocumentType::ProofOfAddress]);

        $this->review($doc, true);

        $this->assertNotSame(KycStatus::Verified, $user->fresh()->kyc_status, 'GAP: users.kyc_status became verified from a proof of address.');
    }

    public function test_approving_an_identity_document_makes_the_account_verified_and_a_refused_selfie_does_not_undo_it(): void
    {
        $user = User::factory()->create();
        $id = KycDocument::factory()->create(['user_id' => $user->id, 'document_type' => KycDocumentType::NationalId]);
        $selfie = KycDocument::factory()->create(['user_id' => $user->id, 'document_type' => KycDocumentType::Selfie]);

        $this->review($id, true);
        $this->assertSame(KycStatus::Verified, $user->fresh()->kyc_status);

        $this->review($selfie, false);
        $this->assertSame(KycStatus::Verified, $user->fresh()->kyc_status, 'GAP: refusing a selfie overwrote the identity verdict.');
    }

    public function test_a_later_verified_proof_of_address_cannot_replace_the_legal_name_from_the_identity_document(): void
    {
        $user = User::factory()->create();
        KycDocument::factory()->verified()->create([
            'user_id' => $user->id,
            'document_type' => KycDocumentType::NationalId,
            'verified_at' => now()->subDay(),
            'metadata' => ['legal_name' => 'Somchai Jaidee'],
        ]);
        KycDocument::factory()->verified()->create([
            'user_id' => $user->id,
            'document_type' => KycDocumentType::ProofOfAddress,
            'verified_at' => now(),
            'metadata' => ['legal_name' => 'Somebody Else'],
        ]);

        $mismatch = app(MemberBankAccountService::class)->detectKycNameMismatch($user, 'Somchai Jaidee');

        $this->assertFalse($mismatch, 'GAP: the newest verified document (a proof of address) decided the legal name.');
    }

    public function test_resync_command_repairs_a_polluted_status_and_a_dry_run_changes_nothing(): void
    {
        $user = User::factory()->create();
        KycDocument::factory()->verified()->create(['user_id' => $user->id, 'document_type' => KycDocumentType::ProofOfAddress]);
        User::query()->whereKey($user->id)->update(['kyc_status' => KycStatus::Verified->value]); // the old, wrong state

        $this->artisan('kyc:resync-user-status')->assertExitCode(0);
        $this->assertSame(KycStatus::Verified, $user->fresh()->kyc_status, 'Dry run must not write.');

        $this->artisan('kyc:resync-user-status', ['--write' => true])->assertExitCode(0);
        $this->assertNotSame(KycStatus::Verified, $user->fresh()->kyc_status);
    }
}
