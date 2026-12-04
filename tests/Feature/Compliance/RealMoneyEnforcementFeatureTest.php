<?php

declare(strict_types=1);

namespace Tests\Feature\Compliance;

use App\Exceptions\FinancialException;
use App\Models\User;
use App\Services\Compliance\MoneyShutdownControlService;
use App\Services\Compliance\RealMoneyGate;
use App\Services\Compliance\RealMoneyTechnicalReadinessService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * The licence and the runtime control, consulted from inside the money paths, with the real container and the real
 * runtime-control table. The pure logic is pinned in Tests\Unit\Compliance\RealMoneyEnforcementTest; this suite
 * pins the wiring: the container builds the gate, the console command moves the control, and the readiness report
 * tells the same story as the money paths.
 *
 * `Tests\TestCase` runs in the `testing` environment, where enforcement is off unless REAL_MONEY_ENFORCEMENT=enforce,
 * so every test here rehearses it with that setting - exactly what a staging box does.
 */
final class RealMoneyEnforcementFeatureTest extends TestCase
{
    use DatabaseTruncation;

    private function control(): MoneyShutdownControlService
    {
        return app(MoneyShutdownControlService::class);
    }

    private function admin(): User
    {
        $this->seed(RolePermissionSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user->refresh();
    }

    /** @param  array<string, string>  $licence  fields to override on an otherwise valid licence */
    private function rehearse(array $licence = [], bool $switchOpen = true): void
    {
        config([
            'real_money.enabled' => $switchOpen,
            'real_money.enforcement.mode' => 'enforce',
            'real_money.license' => array_replace([
                'issuer' => 'Example Licensing Authority',
                'scope' => 'lottery',
                'expiry' => date('Y-m-d', strtotime('+2 years')),
                'countries' => 'TH',
                'signature' => 'operator-supplied',
            ], $licence),
            'real_money.authorized_countries' => ['TH'],
            'payment.country' => 'TH',
        ]);
    }

    private function refusal(callable $call): FinancialException
    {
        try {
            $call();
        } catch (FinancialException $e) {
            return $e;
        }

        $this->fail('Expected a FinancialException, none was thrown.');
    }

    // ------------------------------------------------------------------ the gate, through the container

    public function test_the_gate_refuses_an_invalid_licence_in_a_rehearsal(): void
    {
        $this->rehearse(['issuer' => '']);

        $e = $this->refusal(fn () => app(RealMoneyGate::class)->assertOpen('deposit'));

        self::assertSame('real_money_not_licensed', $e->errorCode());
        self::assertSame('real_money.license.issuer_missing', $e->contextValue('licence_reason'));
    }

    public function test_the_gate_refuses_while_the_runtime_control_is_closed_and_admits_once_it_is_opened(): void
    {
        $this->rehearse();

        $e = $this->refusal(fn () => app(RealMoneyGate::class)->assertOpen('bet'));
        self::assertSame('real_money_control_closed', $e->errorCode());

        $this->control()->open($this->admin(), 'rehearsal: control opened');

        app(RealMoneyGate::class)->assertOpen('bet');
        self::addToAssertionCount(1);

        $this->control()->close($this->admin(), 'rehearsal: control closed again');

        $e = $this->refusal(fn () => app(RealMoneyGate::class)->assertOpen('bet'));
        self::assertSame('real_money_control_closed', $e->errorCode());
    }

    public function test_report_mode_leaves_every_money_path_exactly_as_it_was(): void
    {
        config([
            'real_money.enabled' => true,
            'real_money.enforcement.mode' => 'report',
            'real_money.license.issuer' => '',
        ]);

        app(RealMoneyGate::class)->assertOpen('deposit');
        app(RealMoneyGate::class)->assertAdmitted('transfer');
        self::addToAssertionCount(1);
    }

    public function test_the_internal_money_paths_refuse_a_closed_switch_in_a_rehearsal(): void
    {
        $this->rehearse(switchOpen: false);

        $e = $this->refusal(fn () => app(RealMoneyGate::class)->assertAdmitted('transfer'));

        self::assertSame('real_money_disabled', $e->errorCode());
    }

    // ------------------------------------------------------------------ the console command

    public function test_status_reads_and_changes_nothing(): void
    {
        $this->artisan('money:control', ['action' => 'status'])
            ->expectsOutputToContain('Runtime money control')
            ->assertExitCode(0);

        self::assertTrue($this->control()->isClosed());
    }

    public function test_status_can_be_printed_as_json(): void
    {
        Artisan::call('money:control', ['action' => 'status', '--json' => true]);

        $report = json_decode(Artisan::output(), true);

        self::assertIsArray($report);
        self::assertSame('closed', $report['runtime_control']['state']);
        self::assertFalse($report['money_can_move']);
        self::assertArrayHasKey('licence', $report);
    }

    public function test_an_administrator_opens_and_closes_the_control_and_the_service_records_it(): void
    {
        $admin = $this->admin();

        $this->artisan('money:control', ['action' => 'open', '--actor' => $admin->email, '--reason' => 'Go-live approved', '--force' => true])
            ->assertExitCode(0);

        self::assertTrue($this->control()->isOpen());
        self::assertSame((int) $admin->id, $this->control()->status()['changed_by_user_id']);
        self::assertSame('Go-live approved', $this->control()->status()['reason']);

        $this->artisan('money:control', ['action' => 'close', '--actor' => (string) $admin->id, '--reason' => 'Incident: halting money', '--force' => true])
            ->assertExitCode(0);

        self::assertTrue($this->control()->isClosed());
    }

    public function test_the_command_refuses_without_an_actor_a_reason_or_an_administrator(): void
    {
        $admin = $this->admin();
        $player = User::factory()->create();

        $this->artisan('money:control', ['action' => 'open', '--reason' => 'no actor', '--force' => true])->assertExitCode(1);
        $this->artisan('money:control', ['action' => 'open', '--actor' => $admin->email, '--force' => true])->assertExitCode(1);
        $this->artisan('money:control', ['action' => 'open', '--actor' => $player->email, '--reason' => 'a player tries', '--force' => true])->assertExitCode(1);
        $this->artisan('money:control', ['action' => 'open', '--actor' => 'nobody@example.invalid', '--reason' => 'unknown', '--force' => true])->assertExitCode(1);
        $this->artisan('money:control', ['action' => 'open', '--actor' => $admin->email, '--reason' => 'bad revision', '--revision' => 'abc', '--force' => true])->assertExitCode(1);

        self::assertTrue($this->control()->isClosed(), 'A refused command moved the control.');
    }

    public function test_an_unknown_action_is_invalid_and_opening_without_confirmation_changes_nothing(): void
    {
        $admin = $this->admin();

        $this->artisan('money:control', ['action' => 'resume'])->assertExitCode(2);

        $this->artisan('money:control', ['action' => 'open', '--actor' => $admin->email, '--reason' => 'unconfirmed'])
            ->expectsConfirmation('Open the runtime money control? This is recorded against the administrator you named.', 'no')
            ->assertExitCode(1);

        self::assertTrue($this->control()->isClosed());
    }

    // ------------------------------------------------------------------ the readiness report

    public function test_the_readiness_report_names_the_licence_where_enforcement_applies(): void
    {
        $this->rehearse(['expiry' => '2000-01-01']);

        $blockers = implode(' | ', app(RealMoneyTechnicalReadinessService::class)->liveOperationBlockers());

        self::assertStringContainsString('the real-money licence is not valid (real_money.license.expired)', $blockers);
        self::assertStringNotContainsString('live activation is separately controlled', $blockers, 'The report still claims activation is unavailable on a box that enforces the licence and the control itself.');
    }

    public function test_the_readiness_report_keeps_the_phase_line_where_enforcement_does_not_apply(): void
    {
        config(['real_money.enforcement.mode' => 'report']);

        $blockers = implode(' | ', app(RealMoneyTechnicalReadinessService::class)->liveOperationBlockers());

        self::assertStringContainsString('live activation is separately controlled', $blockers);
        self::assertStringNotContainsString('the real-money licence is not valid', $blockers);
    }
}
