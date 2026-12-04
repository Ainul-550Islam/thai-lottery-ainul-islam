<?php

declare(strict_types=1);

namespace Tests\Unit\Payment;

use App\Exceptions\FinancialException;
use App\Services\Payment\ManualMerchantFactsVerifier;
use PHPUnit\Framework\TestCase;

/**
 * The manual bKash/Nagad rail used to credit the amount the PLAYER asked for, whatever had arrived. These tests pin
 * the check that staff must type the amount and the sender they read in the merchant app, and that both must match.
 * Pure PHP: no database, no container.
 */
final class ManualMerchantFactsVerifierTest extends TestCase
{
    private function verify(?string $received, ?string $sender, bool $required = true, string $deposit = '1000.00', string $claimed = '01712345678'): array
    {
        return (new ManualMerchantFactsVerifier())->assertMatches($deposit, $claimed, $received, $sender, $required);
    }

    private function code(callable $call): string
    {
        try {
            $call();
        } catch (FinancialException $e) {
            return (string) $e->errorCode();
        }

        $this->fail('Expected a FinancialException, none was thrown.');
    }

    // ------------------------------------------------------------------ the amount

    public function test_the_amount_read_in_the_merchant_app_must_equal_the_deposit_to_the_paisa(): void
    {
        foreach (['1000', '1000.0', '1000.00', ' 1,000.00 ', '1 000'] as $typed) {
            self::assertSame('1000.00', $this->verify($typed, '01712345678')['received_amount'], '['.$typed.']');
        }

        foreach (['999.99', '1000.01', '500', '1001', '100', '10000'] as $typed) {
            self::assertSame('manual_settlement_amount_mismatch', $this->code(fn () => $this->verify($typed, '01712345678')), '['.$typed.']');
        }
    }

    public function test_a_short_payment_is_never_credited_as_the_full_deposit(): void
    {
        self::assertSame(
            'manual_settlement_amount_mismatch',
            $this->code(fn () => $this->verify('900.00', '01712345678', deposit: '1000.00')),
        );
    }

    public function test_malformed_amounts_are_invalid_not_silently_rounded(): void
    {
        foreach (['abc', '-1000', '0', '0.00', '1000.001', '1e3', '१०००', '10 00 BDT', '1000.'] as $typed) {
            self::assertSame('manual_settlement_amount_invalid', $this->code(fn () => $this->verify($typed, '01712345678')), '['.$typed.']');
        }
    }

    public function test_decimal_deposits_compare_exactly(): void
    {
        self::assertSame('1250.50', $this->verify('1250.5', '01712345678', deposit: '1250.50')['received_amount']);
        self::assertSame('manual_settlement_amount_mismatch', $this->code(fn () => $this->verify('1250.51', '01712345678', deposit: '1250.50')));
    }

    // ------------------------------------------------------------------ the sender

    public function test_the_sender_number_is_compared_in_its_canonical_form(): void
    {
        foreach (['01712345678', '+8801712345678', '8801712345678', '017-1234 5678', ' 01712345678 '] as $typed) {
            self::assertSame('01712345678', $this->verify('1000', $typed)['sender_number'], '['.$typed.']');
        }
    }

    public function test_a_genuine_trxid_paid_by_somebody_else_is_caught_by_the_sender(): void
    {
        self::assertSame('manual_settlement_sender_mismatch', $this->code(fn () => $this->verify('1000', '01898765432')));
    }

    public function test_malformed_sender_numbers_are_invalid(): void
    {
        foreach (['12345', '0121234567', '+8801212345678', 'abcdefghijk', '0171234567'] as $typed) {
            self::assertSame('manual_settlement_sender_invalid', $this->code(fn () => $this->verify('1000', $typed)), '['.$typed.']');
        }
    }

    // ------------------------------------------------------------------ required or optional

    public function test_where_enforcement_applies_both_facts_are_mandatory(): void
    {
        self::assertSame('manual_settlement_amount_required', $this->code(fn () => $this->verify(null, '01712345678')));
        self::assertSame('manual_settlement_amount_required', $this->code(fn () => $this->verify('   ', '01712345678')));
        self::assertSame('manual_settlement_sender_required', $this->code(fn () => $this->verify('1000', null)));
        self::assertSame('manual_settlement_sender_required', $this->code(fn () => $this->verify('1000', '')));
    }

    public function test_elsewhere_a_missing_fact_is_accepted_so_existing_callers_keep_working(): void
    {
        self::assertSame(['received_amount' => null, 'sender_number' => null], $this->verify(null, null, required: false));
        self::assertSame(['received_amount' => '1000.00', 'sender_number' => null], $this->verify('1000', null, required: false));
    }

    public function test_a_fact_that_is_given_must_match_even_where_it_is_optional(): void
    {
        self::assertSame('manual_settlement_amount_mismatch', $this->code(fn () => $this->verify('999', null, required: false)));
        self::assertSame('manual_settlement_sender_mismatch', $this->code(fn () => $this->verify(null, '01898765432', required: false)));
        self::assertSame('manual_settlement_amount_invalid', $this->code(fn () => $this->verify('x', null, required: false)));
    }

    public function test_the_amount_is_checked_before_the_sender(): void
    {
        self::assertSame('manual_settlement_amount_mismatch', $this->code(fn () => $this->verify('1', '01898765432')));
    }

    public function test_a_refusal_never_reveals_the_expected_amount(): void
    {
        try {
            $this->verify('999.99', '01712345678');
        } catch (FinancialException $e) {
            self::assertStringNotContainsString('1000', $e->getMessage());
            self::assertStringContainsString('Nothing was credited', $e->getMessage());

            return;
        }

        $this->fail('Expected a refusal.');
    }
}
