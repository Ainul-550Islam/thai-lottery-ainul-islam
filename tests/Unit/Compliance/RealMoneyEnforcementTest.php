<?php

declare(strict_types=1);

namespace Tests\Unit\Compliance;

use App\Exceptions\FinancialException;
use App\Services\Compliance\RealMoneyEnforcement;
use App\Services\Compliance\RealMoneyGate;
use App\Services\License\LicenseService;
use Illuminate\Config\Repository;
use PHPUnit\Framework\TestCase;

/**
 * The licence and the runtime control used to be declared and never consulted. These tests pin what
 * RealMoneyEnforcement and the gate now do - without a database, a container or a framework boot: the
 * runtime control and the provider controls are handed in as recording closures.
 */
final class RealMoneyEnforcementTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->calls = [];
    }

    /** @param  array<string, mixed>  $overrides */
    private function config(array $overrides = []): Repository
    {
        return new Repository(array_replace_recursive([
            'app' => ['env' => 'production'],
            'payment' => ['country' => 'TH'],
            'real_money' => [
                'enabled' => true,
                'enforcement' => ['mode' => 'report'],
                'control' => ['technical_readiness_mode' => 'report', 'lane_readiness_mode' => 'report'],
                'license' => [
                    'issuer' => 'Example Licensing Authority',
                    'scope' => 'lottery',
                    'expiry' => date('Y-m-d', strtotime('+2 years')),
                    'countries' => 'TH',
                    'signature' => 'operator-supplied',
                ],
                'authorized_countries' => ['TH'],
                'not_licensed' => ['code' => 'real_money_not_licensed', 'message' => 'Real-money operations require a valid licence.'],
            ],
        ], $overrides));
    }

    private function enforcement(Repository $config, bool $controlOpen = true): RealMoneyEnforcement
    {
        return new RealMoneyEnforcement(
            $config,
            new LicenseService((array) $config->get('real_money')),
            function (string $operation) use ($controlOpen): void {
                $this->calls[] = 'control:'.$operation;

                if (! $controlOpen) {
                    throw FinancialException::withCode('real_money_control_closed', 'the runtime money control is closed', ['operation' => $operation]);
                }
            },
            function (string $operation, ?string $amount, $currency): void {
                $this->calls[] = 'provider:'.$operation.':'.($amount ?? '-').':'.($currency ?? '-');
            },
        );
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

    // ------------------------------------------------------------------ where it applies

    public function test_nothing_is_consulted_where_enforcement_does_not_apply(): void
    {
        $config = $this->config(['app' => ['env' => 'testing'], 'real_money' => ['license' => ['issuer' => '']]]);

        $this->enforcement($config)->assertEnforced('deposit', '100.00', 'THB');

        self::assertSame([], $this->calls);
        self::assertFalse($this->enforcement($config)->enforcing());
        self::assertSame('report', $this->enforcement($config)->mode());
    }

    public function test_production_always_enforces_whatever_the_configuration_says(): void
    {
        foreach (['report', 'off', 'false', '', 'enforce'] as $value) {
            $enforcement = $this->enforcement($this->config(['real_money' => ['enforcement' => ['mode' => $value]]]));

            self::assertTrue($enforcement->enforcing(), 'production with mode ['.$value.'] stopped enforcing');
            self::assertSame('enforce', $enforcement->mode());
        }
    }

    public function test_outside_production_only_the_exact_word_enforce_enforces(): void
    {
        foreach (['enforce', ' ENFORCE ', 'Enforce'] as $value) {
            $enforcement = $this->enforcement($this->config(['app' => ['env' => 'staging'], 'real_money' => ['enforcement' => ['mode' => $value]]]));

            self::assertTrue($enforcement->enforcing(), '['.$value.'] should enforce');
        }

        foreach (['enforc', 'on', 'true', '1', 'report', ''] as $value) {
            $enforcement = $this->enforcement($this->config(['app' => ['env' => 'staging'], 'real_money' => ['enforcement' => ['mode' => $value]]]));

            self::assertFalse($enforcement->enforcing(), '['.$value.'] must not enforce: a typo may not start refusing a rehearsal either');
        }
    }

    // ------------------------------------------------------------------ the licence

    public function test_an_invalid_licence_is_refused_before_the_runtime_control_is_asked(): void
    {
        $config = $this->config(['real_money' => ['license' => ['expiry' => '2000-01-01']]]);

        $e = $this->refusal(fn () => $this->enforcement($config)->assertEnforced('bet'));

        self::assertSame('real_money_not_licensed', $e->errorCode());
        self::assertSame('real_money.license.expired', $e->contextValue('licence_reason'));
        self::assertSame('bet', $e->contextValue('operation'));
        self::assertSame([], $this->calls, 'The runtime control was read although the licence had already refused.');
    }

    public function test_every_missing_licence_field_refuses(): void
    {
        foreach (['issuer', 'scope', 'expiry', 'countries', 'signature'] as $field) {
            $config = $this->config(['real_money' => ['license' => [$field => '']]]);

            $e = $this->refusal(fn () => $this->enforcement($config)->assertEnforced('deposit'));

            self::assertSame('real_money_not_licensed', $e->errorCode(), $field);
            self::assertSame("real_money.license.{$field}_missing", $e->contextValue('licence_reason'), $field);
        }
    }

    public function test_a_licence_that_does_not_cover_the_deployment_country_refuses(): void
    {
        $config = $this->config(['payment' => ['country' => 'BD'], 'real_money' => ['authorized_countries' => ['TH']]]);

        $e = $this->refusal(fn () => $this->enforcement($config)->assertEnforced('withdrawal'));

        self::assertSame('real_money_not_licensed', $e->errorCode());
        self::assertSame('real_money.license.country_not_authorized', $e->contextValue('licence_reason'));
    }

    public function test_the_licence_blocker_agrees_with_the_refusal(): void
    {
        $valid = $this->enforcement($this->config());
        self::assertNull($valid->licenceBlocker());

        $expired = $this->enforcement($this->config(['real_money' => ['license' => ['expiry' => '2000-01-01']]]));
        self::assertStringContainsString('real_money.license.expired', (string) $expired->licenceBlocker());
    }

    // ------------------------------------------------------------------ the runtime control

    public function test_a_closed_runtime_control_refuses_once_the_licence_has_passed(): void
    {
        $e = $this->refusal(fn () => $this->enforcement($this->config(), controlOpen: false)->assertEnforced('bet'));

        self::assertSame('real_money_control_closed', $e->errorCode());
        self::assertSame(['control:bet'], $this->calls);
    }

    public function test_a_valid_licence_and_an_open_control_admit_and_a_bet_never_reaches_the_provider_controls(): void
    {
        $this->enforcement($this->config())->assertEnforced('bet', '50.00', 'THB');

        self::assertSame(['control:bet'], $this->calls);
    }

    // ------------------------------------------------------------------ provider controls

    public function test_deposits_and_withdrawals_consult_the_provider_controls_only_when_one_of_them_enforces(): void
    {
        $this->enforcement($this->config())->assertEnforced('deposit', '100.00', 'THB');
        self::assertSame(['control:deposit'], $this->calls, 'report mode must not run the readiness estate');

        $this->calls = [];
        $config = $this->config(['real_money' => ['control' => ['technical_readiness_mode' => 'enforce']]]);

        $this->enforcement($config)->assertEnforced('deposit', '100.00', 'THB');
        $this->enforcement($config)->assertEnforced('withdrawal', '40.00', 'THB');
        $this->enforcement($config)->assertEnforced('payout', '40.00', 'THB');
        $this->enforcement($config)->assertEnforced('conversion', '40.00', 'THB');

        self::assertSame([
            'control:deposit', 'provider:deposit:100.00:THB',
            'control:withdrawal', 'provider:withdrawal:40.00:THB',
            'control:payout',
            'control:conversion',
        ], $this->calls);
    }

    public function test_the_lane_control_alone_also_switches_the_provider_check_on(): void
    {
        $config = $this->config(['real_money' => ['control' => ['lane_readiness_mode' => 'enforce']]]);

        $this->enforcement($config)->assertEnforced('deposit', '10.00', 'BDT');

        self::assertSame(['control:deposit', 'provider:deposit:10.00:BDT'], $this->calls);
    }

    // ------------------------------------------------------------------ the gate

    private function gate(Repository $config, bool $controlOpen = true): RealMoneyGate
    {
        return (new RealMoneyGate($config))->withEnforcement($this->enforcement($config, $controlOpen));
    }

    public function test_the_master_switch_is_still_asked_first_and_refuses_in_every_environment(): void
    {
        foreach (['production', 'testing', 'staging'] as $env) {
            $config = $this->config(['app' => ['env' => $env], 'real_money' => ['enabled' => 'yes']]);

            $e = $this->refusal(fn () => $this->gate($config)->assertOpen('deposit'));

            self::assertSame('real_money_disabled', $e->errorCode(), $env);
        }

        self::assertSame([], $this->calls, 'Something was consulted before the master switch answered.');
    }

    public function test_outside_enforcement_an_open_switch_is_all_that_assertOpen_asks(): void
    {
        $config = $this->config(['app' => ['env' => 'testing'], 'real_money' => ['license' => ['issuer' => '']]]);

        $this->gate($config)->assertOpen('bet');

        self::assertSame([], $this->calls);
    }

    public function test_in_production_assertOpen_asks_for_the_licence_and_the_control_after_the_switch(): void
    {
        $this->gate($this->config())->assertOpen('bet');
        self::assertSame(['control:bet'], $this->calls);

        $e = $this->refusal(fn () => $this->gate($this->config(['real_money' => ['license' => ['signature' => '']]]))->assertOpen('bet'));
        self::assertSame('real_money_not_licensed', $e->errorCode());

        $e = $this->refusal(fn () => $this->gate($this->config(), controlOpen: false)->assertOpen('bet'));
        self::assertSame('real_money_control_closed', $e->errorCode());
    }

    public function test_assertAdmitted_does_nothing_where_enforcement_does_not_apply_even_with_the_switch_closed(): void
    {
        $config = $this->config(['app' => ['env' => 'testing'], 'real_money' => ['enabled' => false]]);

        $this->gate($config)->assertAdmitted('transfer');

        self::assertSame([], $this->calls);
    }

    public function test_assertAdmitted_in_production_refuses_a_closed_switch_before_anything_else(): void
    {
        $config = $this->config(['real_money' => ['enabled' => false]]);

        $e = $this->refusal(fn () => $this->gate($config)->assertAdmitted('conversion'));

        self::assertSame('real_money_disabled', $e->errorCode());
        self::assertSame('conversion', $e->contextValue('operation'));
        self::assertSame([], $this->calls);
    }

    public function test_assertAdmitted_in_production_runs_the_whole_chain(): void
    {
        $this->gate($this->config())->assertAdmitted('payout');
        self::assertSame(['control:payout'], $this->calls);

        $e = $this->refusal(fn () => $this->gate($this->config(['real_money' => ['license' => ['issuer' => '']]]))->assertAdmitted('payout'));
        self::assertSame('real_money_not_licensed', $e->errorCode());

        $e = $this->refusal(fn () => $this->gate($this->config(), controlOpen: false)->assertAdmitted('payout'));
        self::assertSame('real_money_control_closed', $e->errorCode());
    }

    public function test_a_rehearsal_with_enforce_behaves_like_production(): void
    {
        $config = $this->config(['app' => ['env' => 'staging'], 'real_money' => ['enforcement' => ['mode' => 'enforce'], 'license' => ['issuer' => '']]]);

        $e = $this->refusal(fn () => $this->gate($config)->assertOpen('deposit'));

        self::assertSame('real_money_not_licensed', $e->errorCode());
    }
}
