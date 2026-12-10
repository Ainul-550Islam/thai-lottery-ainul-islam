<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Services\Operations\ProviderReadinessService;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Drift guard for config/operations_readiness.php: every configuration key a lane declares must exist in the real
 * configuration. Otherwise the readiness report answers LANE_NOT_DECLARED for a lane that is in fact declared, and an
 * operator is sent looking for a gap that does not exist while the real gap goes unnamed.
 *
 * Found by the wiring audit: payment.promptpay declared payment.gateways.promptpay.target, which no config file defines
 * (config/payment.php, .env*, PromptPayGateway and the preflight checks all use merchant_id).
 *
 * The one deliberate exception is otp.account: no OTP configuration exists yet, and OperationsReadinessReportTest pins that.
 */
final class ReadinessDeclarationsMatchConfigTest extends TestCase
{
    private const DELIBERATELY_UNDECLARED = ['otp.account'];

    #[Test]
    public function every_declared_and_credential_key_of_every_lane_exists_in_configuration(): void
    {
        $lanes = (array) config('operations_readiness.lanes', []);
        $this->assertNotEmpty($lanes);

        $absent = [];
        foreach ($lanes as $name => $definition) {
            if (in_array($name, self::DELIBERATELY_UNDECLARED, true)) {
                continue;
            }

            $keys = array_merge((array) ($definition['declared'] ?? []), (array) ($definition['credentials'] ?? []));
            foreach ($keys as $key) {
                if (! Config::has((string) $key)) {
                    $absent[] = $name.' -> '.$key;
                }
            }
        }

        $this->assertSame([], $absent, 'readiness declares configuration keys that no config file defines');
    }

    #[Test]
    public function the_promptpay_lane_is_judged_on_the_merchant_id_the_gateway_reads(): void
    {
        config([
            'payment.gateways.promptpay.enabled' => false,
            'payment.gateways.promptpay.merchant_id' => null,
            'payment.gateways.promptpay.webhook_secret' => null,
        ]);
        $off = app(ProviderReadinessService::class)->lane('payment.promptpay');

        $this->assertSame([], $off['undeclared']);
        $this->assertSame(ProviderReadinessService::NOT_CONFIGURED, $off['state']);
        $this->assertContains('payment.gateways.promptpay.merchant_id', $off['missing']);
        $this->assertContains('payment.gateways.promptpay.webhook_secret', $off['missing']);

        config(['payment.gateways.promptpay.enabled' => true]);
        $on = app(ProviderReadinessService::class)->lane('payment.promptpay');

        $this->assertSame(ProviderReadinessService::ENABLED_WITHOUT_CREDENTIALS, $on['state']);

        config([
            'payment.gateways.promptpay.merchant_id' => '0812345678',
            'payment.gateways.promptpay.webhook_secret' => 'secret',
        ]);
        $ready = app(ProviderReadinessService::class)->lane('payment.promptpay');

        $this->assertSame([], $ready['missing']);
        $this->assertSame(ProviderReadinessService::CONFIGURED, $ready['state']);
    }

    #[Test]
    public function only_the_otp_lane_is_left_undeclared(): void
    {
        $undeclared = [];
        foreach (app(ProviderReadinessService::class)->lanes() as $name => $lane) {
            if ($lane['state'] === ProviderReadinessService::LANE_NOT_DECLARED) {
                $undeclared[] = $name;
            }
        }

        $this->assertSame(self::DELIBERATELY_UNDECLARED, $undeclared);
    }
}
