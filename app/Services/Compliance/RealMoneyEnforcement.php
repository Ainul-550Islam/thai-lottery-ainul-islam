<?php

declare(strict_types=1);

namespace App\Services\Compliance;

use App\Enums\Currency;
use App\Exceptions\FinancialException;
use App\Exceptions\RealMoneyNotLicensedException;
use App\Services\License\LicenseService;
use Closure;
use Illuminate\Config\Repository;

/**
 * Enforces what the real-money configuration only ever DECLARED.
 *
 * WHAT WAS MISSING
 * `config/real_money.php` says that a deployment without a valid licence cannot move money, and
 * `MoneyShutdownControlService` says that money moves only while its runtime control is open. Neither was
 * consulted by any money path: the licence middleware is attached to no route, and the only thing every service
 * asked was the master switch. This class is the missing consultation. It is called from exactly one place per
 * path - `RealMoneyGate` - so a money service cannot forget half of it.
 *
 * WHAT IT ENFORCES, IN THIS ORDER
 *   1. the licence      (LicenseService: issuer, scope, expiry, countries, signature; the deployment's country
 *                        must be one the licence authorises)
 *   2. the runtime control   (MoneyShutdownControlService: the audited halt latch, closed by default)
 *   3. for deposits and withdrawals only, the readiness and provider-lane controls - and only when one of them
 *      is switched to `enforce` (MoneyOperationControlService), because they run the whole readiness estate and
 *      do not belong on a per-bet hot path.
 * The master switch is asked BEFORE this class by the caller and is not repeated here.
 *
 * WHERE IT APPLIES
 *   - production: ALWAYS. No environment variable can turn it off - a deployment that serves real players does not
 *     get to downgrade its own licence check with a typo.
 *   - anywhere else: only when REAL_MONEY_ENFORCEMENT=enforce, so a staging box can rehearse production behaviour
 *     and the automated test suite is unaffected. An unrecognised value means `report`.
 *
 * WHAT IT CANNOT DO
 * It checks that licence fields are present, unexpired and cover the deployment's country. It cannot know whether
 * the licence is genuine: only the operator can. Entering values that are not a real licence opens the gate and is
 * the operator's false statement, not a working control.
 *
 * Every dependency beyond the configuration is resolved lazily from the container, so building this object is free
 * and a unit test can hand in plain closures.
 */
final class RealMoneyEnforcement
{
    public const MODE_ENFORCE = 'enforce';

    public const MODE_REPORT = 'report';

    /** Operations that go through a payment-provider lane. Only these consult the readiness and lane controls. */
    private const PROVIDER_OPERATIONS = ['deposit', 'withdrawal'];

    /**
     * @param  Closure(string): void|null  $runtimeControl  asks the runtime control; throws when it is closed
     * @param  Closure(string, ?string, Currency|string|null): void|null  $providerControls  asks the readiness and lane controls
     * @param  Closure(): bool|null  $production  overrides the production test (unit tests only)
     */
    public function __construct(
        private readonly Repository $config,
        private readonly ?LicenseService $license = null,
        private readonly ?Closure $runtimeControl = null,
        private readonly ?Closure $providerControls = null,
        private readonly ?Closure $production = null,
    ) {}

    public function isProduction(): bool
    {
        if ($this->production !== null) {
            return ($this->production)() === true;
        }

        return strtolower(trim((string) $this->config->get('app.env', ''))) === 'production';
    }

    /** The mode the configuration asks for. Only the exact word `enforce` enforces; anything else is `report`. */
    public function configuredMode(): string
    {
        $value = strtolower(trim((string) $this->config->get('real_money.enforcement.mode', self::MODE_REPORT)));

        return $value === self::MODE_ENFORCE ? self::MODE_ENFORCE : self::MODE_REPORT;
    }

    /** The mode in force: production is always `enforce`, whatever the configuration says. */
    public function mode(): string
    {
        return $this->isProduction() ? self::MODE_ENFORCE : $this->configuredMode();
    }

    public function enforcing(): bool
    {
        return $this->mode() === self::MODE_ENFORCE;
    }

    /**
     * Refuses the operation unless the licence is valid and the runtime control is open. Does nothing where
     * enforcement does not apply. Never reads the database before the licence has been checked.
     *
     * @throws FinancialException real_money_not_licensed | real_money_control_closed | real_money_control_unavailable
     */
    public function assertEnforced(string $operation = 'real_money', ?string $amount = null, Currency|string|null $currency = null): void
    {
        if (! $this->enforcing()) {
            return;
        }

        $this->assertLicensed($operation);
        $this->assertRuntimeControlOpen($operation);

        if ($this->consultsProviderControls($operation)) {
            $this->askProviderControls($operation, $amount, $currency);
        }
    }

    /**
     * Why the licence would refuse right now, or null when it would not. Used by the readiness report so that the
     * report and the money paths give the same answer.
     */
    public function licenceBlocker(): ?string
    {
        try {
            $this->licenseService()->assertLicensed($this->deploymentCountry());
        } catch (RealMoneyNotLicensedException $e) {
            return 'the real-money licence is not valid ('.$e->errorCode().')';
        }

        return null;
    }

    private function assertLicensed(string $operation): void
    {
        try {
            $this->licenseService()->assertLicensed($this->deploymentCountry());
        } catch (RealMoneyNotLicensedException $e) {
            throw FinancialException::withCode(
                (string) $this->config->get('real_money.not_licensed.code', 'real_money_not_licensed'),
                (string) $this->config->get('real_money.not_licensed.message', 'Real-money operations require a valid licence.'),
                ['operation' => $operation, 'licence_reason' => $e->errorCode()],
                $e,
            );
        }
    }

    private function assertRuntimeControlOpen(string $operation): void
    {
        if ($this->runtimeControl !== null) {
            ($this->runtimeControl)($operation);

            return;
        }

        app(MoneyShutdownControlService::class)->assertOpen($operation);
    }

    private function consultsProviderControls(string $operation): bool
    {
        if (! in_array(strtolower($operation), self::PROVIDER_OPERATIONS, true)) {
            return false;
        }

        return $this->controlMode('technical_readiness_mode') === self::MODE_ENFORCE
            || $this->controlMode('lane_readiness_mode') === self::MODE_ENFORCE;
    }

    private function askProviderControls(string $operation, ?string $amount, Currency|string|null $currency): void
    {
        if ($this->providerControls !== null) {
            ($this->providerControls)($operation, $amount, $currency);

            return;
        }

        app(MoneyOperationControlService::class)->assertAllowed($operation, $amount, $currency);
    }

    private function controlMode(string $key): string
    {
        $value = strtolower(trim((string) $this->config->get('real_money.control.'.$key, self::MODE_REPORT)));

        return $value === self::MODE_ENFORCE ? self::MODE_ENFORCE : self::MODE_REPORT;
    }

    private function licenseService(): LicenseService
    {
        return $this->license ?? app(LicenseService::class);
    }

    private function deploymentCountry(): ?string
    {
        $country = strtoupper(trim((string) $this->config->get('payment.country', '')));

        return $country !== '' ? $country : null;
    }
}
