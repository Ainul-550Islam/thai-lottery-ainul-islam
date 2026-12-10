<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use App\Enums\CommissionStatus;
use App\Enums\WalletType;
use App\Models\Agent;
use App\Models\AgentCommission;
use App\Models\Draw;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * agents:settle-commissions against the real database. These tests cover everything the command decides: which draws
 * are ready, the refusals, and that nothing is created or paid without --commit and every condition.
 *
 * A fully proven settlement (bet and purchase ownership proofs, ledger credit) belongs to the tests of
 * AgentCommissionPayoutService itself; here the writer is reached with commissions that carry no proofs, and the test
 * pins that nothing of them is paid.
 */
final class SettleAgentCommissionsCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Draw $ready;

    private Draw $inHold;

    private Draw $open;

    /** @var list<AgentCommission> */
    private array $commissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        // tests/TestCase.php pins `primary` for the older writer tests; this command is exercised with the production default.
        config([
            'agent.pending.hold_hours_before_payable' => 24,
            'agent.settlement.batch_size' => 100,
            'agent.settlement.target_wallet_type' => WalletType::Commission->value,
        ]);

        $this->owner = User::factory()->create();
        $agent = Agent::factory()->active()->create(['user_id' => $this->owner->getKey()]);
        $this->ready = Draw::factory()->completed(now()->subDays(3))->create();
        $this->inHold = Draw::factory()->completed(now()->subHours(2))->create();
        $this->open = Draw::factory()->open()->create();

        foreach ([$this->ready, $this->inHold, $this->open] as $draw) {
            $this->commissions[] = AgentCommission::factory()->create([
                'agent_id' => $agent->getKey(),
                'draw_id' => $draw->getKey(),
                'reference_number' => 'COM-SETTLE-'.$draw->getKey(),
            ]);
        }
    }

    private function commissionWallets(): int
    {
        return Wallet::query()->where('user_id', $this->owner->getKey())->where('type', WalletType::Commission->value)->count();
    }

    private function allStillAccrued(): bool
    {
        foreach ($this->commissions as $commission) {
            $status = $commission->fresh()?->status;
            if ($status !== CommissionStatus::Accrued) {
                return false;
            }
        }

        return true;
    }

    private function openEverything(): User
    {
        config(['agent.settlement.enabled' => true, 'real_money.enabled' => true]);

        return User::factory()->create();
    }

    public function test_it_needs_exactly_one_of_draw_or_all(): void
    {
        $this->artisan('agents:settle-commissions')->assertExitCode(1);
        $this->artisan('agents:settle-commissions', ['--draw' => (string) $this->ready->getKey(), '--all' => true])->assertExitCode(1);
    }

    public function test_without_commit_it_reports_the_ready_draw_and_changes_nothing(): void
    {
        Artisan::call('agents:settle-commissions', ['--all' => true]);
        $output = Artisan::output();

        $this->assertStringContainsString('Preview only', $output);
        $this->assertStringContainsString('Not payable yet: 1 commission(s) on draws that are not settled, 1 on settled draws still inside the hold', $output);
        $this->assertSame(0, $this->commissionWallets(), 'A preview must not create wallets.');
        $this->assertTrue($this->allStillAccrued());
    }

    public function test_a_real_run_is_refused_while_settlement_is_switched_off(): void
    {
        config(['agent.settlement.enabled' => false, 'real_money.enabled' => true]);
        $reviewer = User::factory()->create();

        $this->artisan('agents:settle-commissions', ['--all' => true, '--commit' => true, '--reviewer' => (string) $reviewer->getKey()])->assertExitCode(1);

        $this->assertSame(0, $this->commissionWallets());
        $this->assertTrue($this->allStillAccrued());
    }

    public function test_a_real_run_is_refused_while_the_real_money_gate_is_closed(): void
    {
        config(['agent.settlement.enabled' => true, 'real_money.enabled' => false]);
        $reviewer = User::factory()->create();

        $this->artisan('agents:settle-commissions', ['--all' => true, '--commit' => true, '--reviewer' => (string) $reviewer->getKey()])->assertExitCode(1);

        $this->assertSame(0, $this->commissionWallets());
        $this->assertTrue($this->allStillAccrued());
    }

    public function test_a_real_run_needs_an_existing_reviewer(): void
    {
        $this->openEverything();

        $this->artisan('agents:settle-commissions', ['--all' => true, '--commit' => true])->assertExitCode(1);
        $this->artisan('agents:settle-commissions', ['--all' => true, '--commit' => true, '--reviewer' => '999999999'])->assertExitCode(1);

        $this->assertSame(0, $this->commissionWallets());
        $this->assertTrue($this->allStillAccrued());
    }

    public function test_a_draw_that_is_not_settled_is_refused(): void
    {
        $this->artisan('agents:settle-commissions', ['--draw' => (string) $this->open->getKey()])->assertExitCode(1);
    }

    public function test_a_draw_inside_the_hold_is_reported_and_not_settled(): void
    {
        $reviewer = $this->openEverything();

        $this->artisan('agents:settle-commissions', ['--draw' => (string) $this->inHold->getKey(), '--commit' => true, '--reviewer' => (string) $reviewer->getKey()])
            ->expectsOutputToContain('still inside the hold')
            ->assertExitCode(0);

        $this->assertSame(0, $this->commissionWallets());
        $this->assertTrue($this->allStillAccrued());
    }

    public function test_commissions_without_their_payout_proofs_are_never_paid(): void
    {
        $reviewer = $this->openEverything();

        $this->artisan('agents:settle-commissions', ['--all' => true, '--commit' => true, '--reviewer' => (string) $reviewer->getKey()])->assertExitCode(1);

        $this->assertTrue($this->allStillAccrued(), 'The writer must refuse commissions that carry no bet and purchase proofs; nothing may be paid.');
        $this->assertSame(1, $this->commissionWallets(), 'The target wallet is created first, outside the writer\'s transaction.');
    }
}
