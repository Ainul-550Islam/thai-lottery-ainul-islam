<?php

declare(strict_types=1);

namespace Tests\Feature\Kyc\Verify;

use App\Enums\KycDocumentType;
use App\Enums\WithdrawalStatus;
use App\Models\KycDocument;
use App\Models\User;
use App\Services\Withdrawal\WithdrawalKycGateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Kyc\Verify\Concerns\MakesWithdrawalRows;
use Tests\TestCase;

/**
 * Found by reading: WithdrawalDisbursementService::disburse() calls markProcessing() inside DB::transaction(); markProcessing()
 * calls recheck(); recheck() calls gate(); gate() refuses to run inside a transaction and recheck() reported that refusal as
 * "detained". Result: a VERIFIED member's approved withdrawal at or above the threshold could never be sent.
 *
 * These tests call recheck() inside a transaction, exactly as disburse() does.
 */
final class KycCliffEdgeRecheckInsideTransactionTest extends TestCase
{
    use MakesWithdrawalRows;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'finance.withdrawal.kyc_gate_enabled' => true,
            'finance.withdrawal.kyc_gate_threshold' => '5000.00',
            'finance.withdrawal.kyc_gate_cumulative_enabled' => false,
        ]);
    }

    /** @return array{verdict: string, anchor: string|null, detention: bool} */
    private function recheckInsideTransaction(int $withdrawalId): array
    {
        return DB::transaction(static fn (): array => app(WithdrawalKycGateService::class)->recheck($withdrawalId));
    }

    public function test_a_verified_member_is_not_detained_at_the_payout_step(): void
    {
        $user = User::factory()->create();
        KycDocument::factory()->verified()->create(['user_id' => $user->id, 'document_type' => KycDocumentType::NationalId]);
        $row = $this->makeWithdrawal($user, '6000.00', WithdrawalStatus::Approved);

        $verdict = $this->recheckInsideTransaction((int) $row->getKey());

        $this->assertFalse($verdict['detention'], 'BUG: the gate refused to run inside the transaction and that was reported as a detention.');
        $this->assertSame('passed', $verdict['verdict']);
    }

    public function test_an_unverified_member_is_still_detained_and_nothing_is_written_inside_the_transaction(): void
    {
        $user = User::factory()->create();
        $row = $this->makeWithdrawal($user, '6000.00', WithdrawalStatus::Approved);

        $verdict = $this->recheckInsideTransaction((int) $row->getKey());

        $this->assertTrue($verdict['detention']);
        $this->assertSame(WithdrawalStatus::Approved, $row->fresh()->status, 'The read-only answer must not change the withdrawal.');
    }

    public function test_a_verified_proof_of_address_alone_is_still_detained(): void
    {
        $user = User::factory()->create();
        KycDocument::factory()->verified()->create(['user_id' => $user->id, 'document_type' => KycDocumentType::ProofOfAddress]);
        $row = $this->makeWithdrawal($user, '6000.00', WithdrawalStatus::Approved);

        $this->assertTrue($this->recheckInsideTransaction((int) $row->getKey())['detention']);
    }

    public function test_below_the_threshold_nothing_is_required(): void
    {
        $user = User::factory()->create();
        $row = $this->makeWithdrawal($user, '1500.00', WithdrawalStatus::Approved);

        $verdict = $this->recheckInsideTransaction((int) $row->getKey());

        $this->assertFalse($verdict['detention']);
        $this->assertSame('below_threshold', $verdict['verdict']);
    }

    public function test_disburse_runs_the_recorded_check_before_its_transaction(): void
    {
        $source = (string) file_get_contents(base_path('app/Services/Payment/WithdrawalDisbursementService.php'));

        $this->assertStringContainsString('cliff-edge KYC check at top level', $source);
        $this->assertLessThan(
            strpos($source, 'PHASE 1: DB Transaction'),
            strpos($source, 'cliff-edge KYC check at top level'),
            'The top-level KYC check must come before Phase 1.',
        );
    }
}
