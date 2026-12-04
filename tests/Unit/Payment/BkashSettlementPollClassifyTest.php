<?php

declare(strict_types=1);

namespace Tests\Unit\Payment;

use App\Services\Payment\BkashSettlementPollService;
use PHPUnit\Framework\TestCase;

/**
 * What a refusal from bKash verification means for the poll. Pure: no database, no HTTP.
 * Nothing here can credit anything - the classification only decides whether to try again, skip, or flag.
 */
final class BkashSettlementPollClassifyTest extends TestCase
{
    public function test_an_unfinished_or_unreachable_payment_is_waiting(): void
    {
        self::assertSame(BkashSettlementPollService::WAITING, BkashSettlementPollService::classify('bkash_payment_verification_failed', 'provider_query_unavailable'));
    }

    public function test_a_deposit_that_is_not_an_original_api_checkout_is_skipped(): void
    {
        self::assertSame(BkashSettlementPollService::SKIPPED, BkashSettlementPollService::classify('bkash_settlement_original_unproven', null));
        self::assertSame(BkashSettlementPollService::SKIPPED, BkashSettlementPollService::classify('bkash_payment_verification_failed', 'original_checkout_not_found'));
    }

    public function test_disagreeing_facts_are_flagged_as_conflicts(): void
    {
        foreach (['provider_facts_mismatch', 'original_checkout_mismatch', 'invalid_provider_amount', 'invalid_callback_identity'] as $reason) {
            self::assertSame(BkashSettlementPollService::CONFLICT, BkashSettlementPollService::classify('bkash_payment_verification_failed', $reason), $reason);
        }
    }

    public function test_anything_unknown_is_unavailable_never_settled(): void
    {
        foreach ([[null, null], ['something_else', null], ['bkash_payment_verification_failed', 'credentials_unavailable'], ['bkash_payment_verification_failed', 'a_reason_nobody_has_seen']] as [$code, $reason]) {
            $outcome = BkashSettlementPollService::classify($code, $reason);

            self::assertSame(BkashSettlementPollService::UNAVAILABLE, $outcome);
            self::assertNotSame(BkashSettlementPollService::SETTLED, $outcome);
        }
    }

    public function test_classification_never_produces_a_settled_outcome(): void
    {
        $codes = [null, 'bkash_payment_verification_failed', 'bkash_settlement_original_unproven', 'x'];
        $reasons = [null, 'provider_query_unavailable', 'original_checkout_not_found', 'provider_facts_mismatch', 'original_checkout_mismatch', 'invalid_provider_amount', 'invalid_callback_identity', 'credentials_unavailable', 'y'];

        foreach ($codes as $code) {
            foreach ($reasons as $reason) {
                self::assertNotSame(BkashSettlementPollService::SETTLED, BkashSettlementPollService::classify($code, $reason));
                self::assertNotSame(BkashSettlementPollService::ALREADY_SETTLED, BkashSettlementPollService::classify($code, $reason));
            }
        }
    }
}
