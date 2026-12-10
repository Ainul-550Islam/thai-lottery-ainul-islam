<?php

declare(strict_types=1);

namespace Tests\Feature\Referral;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * referral:verify-real-api against the real application: the audit runs, its exit code means what it says, and the
 * package's own wiring (page routes, the payout route, the KYC gate, the settlement signature) is in place. It deliberately does NOT
 * demand a clean audit: the lifecycle links (who accrues, who settles) and the closed switches are
 * findings for the operator, not test failures.
 */
final class VerifyReferralRealApiCommandTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{summary: array<string, int>, checks: list<array{group: string, check: string, status: string, detail: string, fix: string}>, exit: int} */
    private function report(array $options = []): array
    {
        $exit = Artisan::call('referral:verify-real-api', ['--json' => true] + $options);
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $report['exit'] = $exit;

        return $report;
    }

    /** @return array<string, string> check name => status */
    private function statuses(array $report): array
    {
        return array_column($report['checks'], 'status', 'check');
    }

    public function test_it_reports_every_group_of_the_chain(): void
    {
        $report = $this->report();
        $groups = array_values(array_unique(array_column($report['checks'], 'group')));

        foreach (['Pages', 'Payout API', 'Engine', 'Settlement', 'Commission lifecycle', 'Switches', 'Schema', 'Bank rail'] as $group) {
            $this->assertContains($group, $groups, 'The audit printed nothing for "'.$group.'".');
        }

        foreach ($report['checks'] as $check) {
            $this->assertContains($check['status'], ['PASS', 'WARN', 'FAIL', 'INFO']);
            $this->assertNotContains('check could not run', [$check['check']], $check['group'].': '.$check['detail']);
        }
    }

    public function test_the_exit_code_is_failure_exactly_when_a_link_fails(): void
    {
        $report = $this->report();

        $this->assertSame($report['summary']['FAIL'] > 0 ? 1 : 0, $report['exit']);
    }

    public function test_the_packages_own_wiring_is_in_place(): void
    {
        $statuses = $this->statuses($this->report());

        foreach ([
            'seven page routes',
            'route api.v1.me.referral-center.payout-requests.store',
            'accepts POST',
            'referral payouts pass the same KYC gate as member withdrawals',
            'the writer credits the configured wallet type',
            'settle(drawId, agentId, reviewerId) signature',
            'tables and columns the pages read',
        ] as $check) {
            $this->assertSame('PASS', $statuses[$check] ?? null, 'Audit check failed: '.$check.'. Run `php artisan referral:verify-real-api` for the reason and the fix.');
        }
    }

    public function test_closed_switches_are_reported_as_warnings_not_hidden(): void
    {
        config(['agent.settlement.enabled' => false, 'payment.withdrawal.enabled' => false]);

        $statuses = $this->statuses($this->report());

        $this->assertSame('WARN', $statuses['agent.settlement.enabled'] ?? null);
        $this->assertSame('WARN', $statuses['payment.withdrawal.enabled'] ?? null);
    }

    public function test_a_member_check_changes_nothing_in_the_database(): void
    {
        $member = User::factory()->create();
        $before = $this->rowCounts();

        $this->report(['--member' => (string) $member->getKey()]);

        $this->assertSame($before, $this->rowCounts(), 'referral:verify-real-api --member must leave every table exactly as it found it.');
    }

    public function test_an_unknown_member_is_reported_not_thrown(): void
    {
        $report = $this->report(['--member' => '999999999']);

        $this->assertSame('FAIL', $this->statuses($report)['user #999999999'] ?? null);
        $this->assertSame(1, $report['exit']);
    }

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (Schema::getTableListing() as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        ksort($counts);

        return $counts;
    }
}
