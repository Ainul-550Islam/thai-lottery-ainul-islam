<?php

declare(strict_types=1);

namespace App\Services\Compliance;

use App\Exceptions\FinancialException;
use Illuminate\Config\Repository;

/**
 * The real-money launch gate.
 *
 * One switch (`real_money.enabled`, env REAL_MONEY_ENABLED) decides whether
 * this deployment may move real money at all: deposits, withdrawals and GLO
 * prize payments. It defaults CLOSED, so a fresh deployment refuses money
 * movement until an operator deliberately opens it after licensing is
 * confirmed.
 *
 * EXACTLY TRUE, NOTHING ELSE
 * `isOpen()` accepts only the boolean `true`. A truthy string ('yes', '1')
 * arriving through a mis-typed config override must not open a money gate —
 * configuration mistakes fail closed here, by design and by test.
 *
 * FAILING CLOSED MEANS MOVING NOTHING
 * `assertOpen()` throws BEFORE any balance is read or written, so a refused
 * operation leaves balances, locks and ledger exactly as it found them.
 *
 * AFTER THE SWITCH: THE LICENCE AND THE RUNTIME CONTROL
 * The switch alone used to be the only thing any money path asked. `assertOpen()`
 * now also asks RealMoneyEnforcement, which checks the licence and the audited
 * runtime control. That check is ALWAYS on in production and, elsewhere, only
 * when REAL_MONEY_ENFORCEMENT=enforce - so a staging box can rehearse it and the
 * automated suite is unaffected. The order never changes: the switch first, with
 * nothing read from the database before it answers.
 *
 * `assertAdmitted()` is the same full check for internal money movements that
 * never had a gate of their own (wallet conversion, balance transfer, payout
 * approval, agent commission, ...). It refuses only where enforcement applies,
 * so wherever enforcement is off those paths behave exactly as before.
 */
final class RealMoneyGate
{
    private ?RealMoneyEnforcement $enforcement = null;

    public function __construct(
        private readonly Repository $config,
    ) {}

    /**
     * A copy of this gate that asks the given enforcement instead of building one from the configuration. For tests
     * that hand in a recording enforcement; production code never calls it, and the container still resolves the
     * gate from its single Repository argument exactly as before.
     */
    public function withEnforcement(RealMoneyEnforcement $enforcement): self
    {
        $copy = clone $this;
        $copy->enforcement = $enforcement;

        return $copy;
    }

    public function isOpen(): bool
    {
        return $this->config->get('real_money.enabled', false) === true;
    }

    /**
     * @throws FinancialException real_money_disabled when the gate is closed
     *                            real_money_not_licensed | real_money_control_closed | real_money_control_unavailable
     *                            when enforcement applies and the licence or the runtime control refuses
     */
    public function assertOpen(string $operation = 'real_money'): void
    {
        $this->assertSwitchOpen($operation);

        $this->enforcement()->assertEnforced($operation);
    }

    /**
     * The full check for an internal money movement. Refuses only where enforcement applies (production, or a
     * rehearsal with REAL_MONEY_ENFORCEMENT=enforce); elsewhere it does nothing, exactly like the path it guards did
     * before it was guarded.
     *
     * @throws FinancialException see assertOpen()
     */
    public function assertAdmitted(string $operation): void
    {
        $enforcement = $this->enforcement();

        if (! $enforcement->enforcing()) {
            return;
        }

        $this->assertSwitchOpen($operation);

        $enforcement->assertEnforced($operation);
    }

    private function assertSwitchOpen(string $operation): void
    {
        if (! $this->isOpen()) {
            throw FinancialException::withCode(
                'real_money_disabled',
                'Real-money operations are disabled on this deployment.',
                ['operation' => $operation],
            );
        }
    }

    private function enforcement(): RealMoneyEnforcement
    {
        return $this->enforcement ??= new RealMoneyEnforcement($this->config);
    }
}
