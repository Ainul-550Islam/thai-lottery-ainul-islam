<?php

declare(strict_types=1);

namespace Tests\Unit\Payment;

use App\Exceptions\FinancialException;
use App\Models\Deposit;
use App\Services\Payment\BankSlipDepositSettlement;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The reference rules and the two guard branches of BankSlipDepositSettlement.
 *
 * Deliberately limited to what needs no table and no factory: it builds a Deposit in memory and sets only
 * `reference_number` and `provider_reference`, the two attributes the class under test reads. The branches
 * that lock and capture the Payment row (a deposit holding its own BANK-SLIP-<number> reference) need real
 * rows and are NOT covered here.
 */
final class BankSlipDepositSettlementTest extends TestCase
{
    private function deposit(?string $referenceNumber, ?string $providerReference): Deposit
    {
        $deposit = new Deposit;
        $deposit->forceFill([
            'reference_number' => $referenceNumber,
            'provider_reference' => $providerReference,
        ]);

        return $deposit;
    }

    #[Test]
    public function its_own_reference_is_the_prefix_plus_the_reference_number(): void
    {
        $this->assertSame('BANK-SLIP-DEP-1001', BankSlipDepositSettlement::ownReference($this->deposit('DEP-1001', null)));
    }

    #[Test]
    public function a_deposit_without_a_reference_number_has_no_own_reference(): void
    {
        $this->assertSame('', BankSlipDepositSettlement::ownReference($this->deposit(null, null)));
        $this->assertSame('', BankSlipDepositSettlement::ownReference($this->deposit('', null)));
    }

    /** @return array<string, array{0: ?string, 1: bool}> */
    public static function stored(): array
    {
        return [
            'nothing stored yet' => [null, true],
            "the slip's own reference" => ['SLIP-REF-1', true],
            "the deposit's own checkout reference" => ['BANK-SLIP-DEP-1001', true],
            'a different slip reference' => ['SLIP-REF-2', false],
            "another deposit's checkout reference" => ['BANK-SLIP-DEP-9999', false],
            'the prefix alone' => ['BANK-SLIP-', false],
            'empty string is a stored value, not nothing' => ['', false],
        ];
    }

    #[Test]
    #[DataProvider('stored')]
    public function a_stored_reference_is_accepted_only_when_it_is_nothing_the_slips_or_its_own(?string $stored, bool $expected): void
    {
        $deposit = $this->deposit('DEP-1001', $stored);

        $this->assertSame($expected, BankSlipDepositSettlement::referenceCompatible($deposit, 'SLIP-REF-1'));
    }

    #[Test]
    public function a_deposit_with_no_reference_number_never_matches_a_checkout_reference(): void
    {
        $deposit = $this->deposit(null, 'BANK-SLIP-');

        $this->assertFalse(BankSlipDepositSettlement::referenceCompatible($deposit, 'SLIP-REF-1'));
    }

    #[Test]
    public function it_refuses_to_run_outside_a_database_transaction(): void
    {
        $this->assertLessThan(1, DB::transactionLevel(), 'this test needs a connection that is not already inside a transaction');

        $this->expectException(FinancialException::class);
        $this->expectExceptionMessage('inside the caller');

        (new BankSlipDepositSettlement)->complete($this->deposit('DEP-1001', null), 'SLIP-REF-1', 'Bank slip deposit', []);
    }

    #[Test]
    public function a_foreign_reference_is_refused_before_anything_is_locked_or_changed(): void
    {
        DB::beginTransaction();

        try {
            $this->expectException(FinancialException::class);
            $this->expectExceptionMessage('different provider reference');

            (new BankSlipDepositSettlement)->complete($this->deposit('DEP-1001', 'SOMEONE-ELSES-REF'), 'SLIP-REF-1', 'Bank slip deposit', []);
        } finally {
            DB::rollBack();
        }
    }
}
