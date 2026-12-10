<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * agents:settle-commissions adds no money logic: it decides WHEN to call the one commission writer,
 * AgentCommissionPayoutService::settle(). This pins every assumption it makes about that writer, so a change on either
 * side fails here and not in production, and pins the policy that settlement stays an operator action: the command is
 * the only production trigger, never a route, a page or a listener.
 *
 * The source is read as text (comments are not code); nothing here needs the application.
 */
final class AgentCommissionSettlementContractTest extends TestCase
{
    private const WRITER = 'app/Services/Agent/AgentCommissionPayoutService.php';

    private const COMMAND = 'app/Console/Commands/SettleAgentCommissionsCommand.php';

    /** The writer and the thin wrappers that delegate to it; they are not triggers. Other classes have unrelated settle() methods (draws, deposits, withdrawals), so a trigger is a file that names a commission writer class AND calls a settling method. */
    private const NOT_TRIGGERS = [
        'AgentCommissionPayoutService.php', 'AgentSettlementService.php', 'AgentCommissionSettlementService.php',
        'AgentCommissionService.php', 'SettleAgentCommissionsCommand.php',
    ];

    #[Test]
    public function the_writer_takes_the_draw_the_agent_and_the_reviewer_as_optional_ids(): void
    {
        $this->assertSame(
            1,
            preg_match('/public function settle\(\s*\?int \$drawId = null,\s*\?int \$agentId = null,\s*\?int \$reviewerId = null,?\s*\)\s*:\s*CommissionSettlementResult/', $this->source(self::WRITER)),
            'AgentCommissionPayoutService::settle() no longer has the signature agents:settle-commissions calls with named arguments: settle(?int $drawId = null, ?int $agentId = null, ?int $reviewerId = null): CommissionSettlementResult.',
        );
    }

    #[Test]
    public function the_writer_credits_the_configured_wallet_type_and_never_the_lowest_wallet_id(): void
    {
        $writer = $this->source(self::WRITER);

        $this->assertStringContainsString('public function targetWalletType(): WalletType', $writer, 'Apply 02-missing-backend/patches/agent-commission-payout-commission-wallet.patch: the writer must expose the wallet type it credits.');
        $this->assertStringContainsString("config('agent.settlement.target_wallet_type'", $writer, 'The wallet type must come from config/agent.php settlement.target_wallet_type.');
        $this->assertStringContainsString("->where('type', \$targetType->value)", $writer, 'The wallet routing must filter by that type.');
        $this->assertSame(0, preg_match("/->where\\('currency', \\\$hint->currency->value\\)->orderBy\\('id'\\)->value\\('id'\\)/", $writer), 'The old routing (the user\'s lowest-id wallet in the currency, whatever its type) is back: commissions would be credited to the cash wallet instead of the commission wallet.');
    }

    #[Test]
    public function the_command_settles_per_settled_draw_and_never_per_agent(): void
    {
        $command = $this->source(self::COMMAND);

        $this->assertStringContainsString('settle(drawId: $drawId, reviewerId: $reviewerId)', $command, 'The command must call the writer per draw with the reviewer.');
        $this->assertSame(0, preg_match('/agentId\s*:/', $command), 'Agent-wide settlement pays commissions of draws that are not settled yet; the command must not use it.');
        $this->assertSame(0, preg_match('/settleForAgent\(/', $command));
        $this->assertStringContainsString('DrawStatus::Completed', $command, 'Only settled (Completed) draws may be settled.');
        $this->assertStringContainsString('agent.pending.hold_hours_before_payable', $command, 'The documented hold must be applied.');
    }

    #[Test]
    public function a_real_run_needs_commit_the_switch_the_gate_and_a_reviewer_before_anything_is_created_or_paid(): void
    {
        $command = $this->source(self::COMMAND);
        $positions = [];
        foreach (["option('commit')", "config('agent.settlement.enabled') !== true", '$realMoney->isOpen()', "option('reviewer')", '$this->settleAll('] as $needle) {
            $position = strpos($command, $needle);
            $this->assertNotFalse($position, 'handle() lost: '.$needle);
            $positions[] = $position;
        }

        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'In handle(): --commit, then the switch, then the gate, then the reviewer, then settleAll(); never the other way round.');
    }

    #[Test]
    public function the_command_is_the_only_production_trigger_of_the_writer(): void
    {
        $triggers = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php' || in_array($file->getFilename(), self::NOT_TRIGGERS, true)) {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());
            if (preg_match('/\b(?:AgentCommissionPayoutService|AgentSettlementService|AgentCommissionSettlementService|AgentCommissionService)\b/', $code) === 1
                && preg_match('/->(?:settle|settleForDraw|settleForAgent)\(/', $code) === 1) {
                $triggers[] = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
            }
        }
        sort($triggers);

        $this->assertSame([], $triggers, 'Settlement pays real money and stays an operator action: only agents:settle-commissions may call the commission writer, never a route, controller, listener or page. Found: '.implode(', ', $triggers));
    }

    private function source(string $path): string
    {
        return (string) file_get_contents(base_path($path));
    }
}
