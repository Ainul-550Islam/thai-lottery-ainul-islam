<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Enums\Currency;
use App\Enums\DepositStatus;
use App\Enums\UserStatus;
use App\Exceptions\FinancialException;
use App\Models\Deposit;
use App\Models\Payment;
use App\Models\User;
use App\Services\Compliance\MoneyShutdownControlService;
use App\Services\Payment\ManualWalletDepositSettlementService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

/**
 * The manual bKash/Nagad rail, with the real database: the wallet is credited only when the amount and the sender
 * staff read in the merchant app match the deposit and the player's claim.
 *
 * Mirrors the setup of BdtManualMobileWalletRailTest (same helpers, same fixtures).
 */
final class ManualRailMerchantFactsTest extends PaymentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        config([
            'payment.currency.default' => 'BDT',
            'payment.country' => 'BD',
            'payment.deposit.enabled' => true,
            'payment.deposit.allowed_methods' => ['bkash', 'nagad'],
            'payment.gateways.nagad.enabled' => true,
            'payment.gateways.nagad.mode' => 'manual',
            'payment.gateways.nagad.merchant_number' => '01711111111',
        ]);
    }

    /** @return array{0: array<string, mixed>, 1: Deposit} a player with a 1000.00 BDT deposit and a submitted claim */
    private function pendingClaim(string $trx = 'REALTRX001', string $sender = '01712345678', string $key = 'merchant-facts-1'): array
    {
        $player = $this->createAdmittedPlayer('100.00', Currency::BDT);
        Sanctum::actingAs($player['user']);

        $response = $this->postJson('/api/v1/deposits', ['amount' => '1000.00', 'method' => 'nagad', 'currency' => 'BDT', 'idempotency_key' => $key]);
        $response->assertStatus(201);
        $reference = (string) $response->json('data.deposit.reference_number');

        $this->postJson('/api/v1/deposits/'.$reference.'/proof', ['sender_number' => $sender, 'trx_id' => $trx])->assertOk();

        return [$player, Deposit::query()->where('reference_number', $reference)->firstOrFail()];
    }

    private ?User $staffUser = null;

    /** One staff member per test: the role seeder runs once, however often a test asks for staff. */
    private function staff(): User
    {
        return $this->staffUser ??= $this->makeStaff();
    }

    private function makeStaff(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create(['status' => UserStatus::Active]);
        $user->assignRole('admin');

        return $user->refresh();
    }

    /** Enforcement as production applies it: switch open, valid licence for BD, runtime control opened by an admin. */
    private function rehearseEnforcement(): void
    {
        config([
            'real_money.enabled' => true,
            'real_money.enforcement.mode' => 'enforce',
            'real_money.license' => [
                'issuer' => 'Example Licensing Authority',
                'scope' => 'lottery',
                'expiry' => date('Y-m-d', strtotime('+2 years')),
                'countries' => 'BD',
                'signature' => 'operator-supplied',
            ],
            'real_money.authorized_countries' => ['BD'],
            'payment.country' => 'BD',
        ]);

        app(MoneyShutdownControlService::class)->open($this->staff(), 'rehearsal: control opened');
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

    public function test_the_matching_amount_and_sender_credit_the_wallet_and_are_recorded(): void
    {
        [$player, $deposit] = $this->pendingClaim();

        $outcome = app(ManualWalletDepositSettlementService::class)->settle($deposit, $this->staff(), 'realtrx001', '1,000.00', '+8801712345678');

        self::assertTrue($outcome['credited']);
        self::assertSame('1100.00', (string) $player['wallet']->fresh()->balance);

        $payment = Payment::query()->where('payable_type', Deposit::class)->where('payable_id', $deposit->id)->firstOrFail();
        self::assertSame('1000.00', data_get($payment->metadata, ManualWalletDepositSettlementService::MARKER.'.received_amount'));
        self::assertSame('01712345678', data_get($payment->metadata, ManualWalletDepositSettlementService::MARKER.'.sender_number'));
    }

    public function test_a_short_payment_credits_nothing_and_leaves_the_deposit_pending(): void
    {
        [$player, $deposit] = $this->pendingClaim();

        foreach (['999.99', '500', '1000.01'] as $typed) {
            $e = $this->refusal(fn () => app(ManualWalletDepositSettlementService::class)->settle($deposit->fresh(), $this->staff(), 'REALTRX001', $typed, '01712345678'));

            self::assertSame('manual_settlement_amount_mismatch', $e->errorCode(), $typed);
        }

        self::assertSame('100.00', (string) $player['wallet']->fresh()->balance);
        self::assertSame(DepositStatus::Pending, $deposit->fresh()->status);
    }

    public function test_a_real_trxid_paid_by_another_number_is_refused(): void
    {
        [$player, $deposit] = $this->pendingClaim();

        $e = $this->refusal(fn () => app(ManualWalletDepositSettlementService::class)->settle($deposit->fresh(), $this->staff(), 'REALTRX001', '1000.00', '01898765432'));

        self::assertSame('manual_settlement_sender_mismatch', $e->errorCode());
        self::assertSame('100.00', (string) $player['wallet']->fresh()->balance);
    }

    public function test_where_enforcement_applies_the_amount_and_the_sender_are_mandatory(): void
    {
        $this->rehearseEnforcement();
        [$player, $deposit] = $this->pendingClaim();
        $service = app(ManualWalletDepositSettlementService::class);

        $e = $this->refusal(fn () => $service->settle($deposit->fresh(), $this->staff(), 'REALTRX001'));
        self::assertSame('manual_settlement_amount_required', $e->errorCode());

        $e = $this->refusal(fn () => $service->settle($deposit->fresh(), $this->staff(), 'REALTRX001', '1000.00'));
        self::assertSame('manual_settlement_sender_required', $e->errorCode());

        self::assertSame('100.00', (string) $player['wallet']->fresh()->balance);

        $outcome = $service->settle($deposit->fresh(), $this->staff(), 'REALTRX001', '1000.00', '01712345678');
        self::assertTrue($outcome['credited']);
        self::assertSame('1100.00', (string) $player['wallet']->fresh()->balance);
    }

    public function test_replaying_a_settled_deposit_does_not_need_the_facts_again(): void
    {
        $this->rehearseEnforcement();
        [$player, $deposit] = $this->pendingClaim();
        $service = app(ManualWalletDepositSettlementService::class);

        $service->settle($deposit->fresh(), $this->staff(), 'REALTRX001', '1000.00', '01712345678');
        $again = $service->settle($deposit->fresh(), $this->staff(), 'REALTRX001');

        self::assertTrue($again['replayed']);
        self::assertSame('1100.00', (string) $player['wallet']->fresh()->balance);
    }
}
