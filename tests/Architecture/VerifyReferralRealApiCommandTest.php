<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * referral:verify-real-api is an audit of the real-money chain, so it must never be able to change anything: no row, no
 * file, no queue, no outbound call, no commit. This reads the command's source with the PHP tokenizer (comments and
 * strings do not count) and fails if it calls anything that writes. The one place that runs code with side effects, the
 * page payload for --member (opening the page may create an empty commission wallet), must sit in a transaction that is
 * rolled back in a `finally`, and the command must have no commit at all.
 *
 * It also pins the audit itself: deleting one of the chain checks fails here instead of quietly shrinking the audit.
 */
final class VerifyReferralRealApiCommandTest extends TestCase
{
    private const SOURCE = 'app/Console/Commands/VerifyReferralRealApiCommand.php';

    /** Method names that write, dispatch, send or commit. */
    private const FORBIDDEN_METHODS = [
        'save', 'update', 'delete', 'forceDelete', 'insert', 'insertGetId', 'upsert', 'truncate', 'increment', 'decrement',
        'create', 'forceCreate', 'firstOrCreate', 'updateOrCreate', 'commit', 'statement', 'unprepared', 'dispatch',
        'dispatchSync', 'send', 'queue', 'put', 'forget', 'flush', 'call', 'callSilent', 'fake',
    ];

    /** Plain functions that write, execute or reach out. */
    private const FORBIDDEN_FUNCTIONS = [
        'file_put_contents', 'fwrite', 'fputs', 'unlink', 'rename', 'copy', 'mkdir', 'rmdir', 'touch', 'chmod', 'exec',
        'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'curl_exec', 'mail', 'file_get_contents',
    ];

    /** Static calls that look like writes but only build an in-memory object. */
    private const ALLOWED_STATIC = ['Request::create'];

    #[Test]
    public function the_audit_command_cannot_change_anything(): void
    {
        $violations = [];
        foreach ($this->calls($this->source()) as [$kind, $owner, $name]) {
            if ($kind === 'function' && in_array($name, self::FORBIDDEN_FUNCTIONS, true)) {
                $violations[] = $name.'()';
            }

            if ($kind !== 'function' && in_array($name, self::FORBIDDEN_METHODS, true) && ! in_array($owner.'::'.$name, self::ALLOWED_STATIC, true)) {
                $violations[] = ($kind === 'static' ? $owner.'::' : '->').$name.'()';
            }
        }

        $this->assertSame([], $violations, 'referral:verify-real-api is read-only; it must not call: '.implode(', ', $violations));
    }

    #[Test]
    public function the_member_check_runs_in_a_transaction_that_is_always_rolled_back(): void
    {
        $source = $this->source();
        $calls = array_map(static fn (array $call): string => $call[1].'::'.$call[2], array_filter($this->calls($source), static fn (array $call): bool => $call[0] === 'static'));

        $this->assertContains('DB::beginTransaction', $calls, 'The page payload for --member must run inside a transaction.');
        $this->assertContains('DB::rollBack', $calls, 'That transaction must be rolled back.');
        $this->assertNotContains('DB::commit', $calls, 'Nothing in this command may be committed.');

        $tokenIds = array_column(array_filter(token_get_all($source), 'is_array'), 0);
        $this->assertContains(T_FINALLY, $tokenIds, 'The rollback must sit in a finally block, so it also happens when the payload throws.');
    }

    #[Test]
    public function every_link_of_the_chain_is_still_audited(): void
    {
        $source = $this->source();

        foreach (['Pages', 'Payout API', 'Engine', 'Settlement', 'Commission lifecycle', 'Switches', 'Schema', 'Bank rail', 'Member'] as $group) {
            $this->assertStringContainsString("'".$group."'", $source, 'The audit lost its "'.$group.'" group.');
        }

        foreach ([
            'api.v1.me.referral-center.payout-requests.store' => 'the payout route',
            'WithdrawalRequestWithHoldService' => 'that the payout request goes through the withdrawal gates',
            'WithdrawalKycGateService' => 'the KYC gate on referral payouts',
            'targetWalletType' => 'the wallet the writer credits',
            'AgentCommissionPayoutService' => 'the commission writer',
            'agents:settle-commissions' => 'who settles commissions',
            'referred_by_agent_id' => 'who attributes a member to an agent',
            'AgentCommission::' => 'who accrues commissions',
            'RealMoneyGate' => 'the real-money gate',
            'payment.withdrawal.enabled' => 'the withdrawal switch',
            'agent.settlement.enabled' => 'the settlement switch',
            'hold_hours_before_payable' => 'the hold before settlement',
            'thai_payout.enabled' => 'the bank rail',
        ] as $needle => $what) {
            $this->assertStringContainsString($needle, $source, 'The audit no longer checks '.$what.'.');
        }

        $this->assertStringContainsString("'referral:verify-real-api", $source);
    }

    private function source(): string
    {
        return (string) file_get_contents(base_path(self::SOURCE));
    }

    /**
     * Every call in the source, comments and strings left out.
     *
     * @return list<array{0: string, 1: string, 2: string}> [kind (method|static|function), owner class for static calls, name]
     */
    private function calls(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($token): bool => ! (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)),
        ));

        $calls = [];
        foreach ($tokens as $i => $token) {
            $name = $tokens[$i + 1] ?? null;
            $open = $tokens[$i + 2] ?? null;

            if (is_array($token) && in_array($token[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                if (is_array($name) && $name[0] === T_STRING && $open === '(') {
                    $calls[] = ['method', '', $name[1]];
                }

                continue;
            }

            if (is_array($token) && $token[0] === T_DOUBLE_COLON) {
                $owner = $tokens[$i - 1] ?? null;
                if (is_array($name) && $name[0] === T_STRING && $open === '(') {
                    $calls[] = ['static', is_array($owner) ? $owner[1] : '', $name[1]];
                }

                continue;
            }

            if (is_array($token) && $token[0] === T_STRING && ($tokens[$i + 1] ?? null) === '(') {
                $before = $tokens[$i - 1] ?? null;
                $declared = is_array($before) && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true);
                if (! $declared) {
                    $calls[] = ['function', '', $token[1]];
                }
            }
        }

        return $calls;
    }
}
