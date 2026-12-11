<?php

declare(strict_types=1);

namespace App\Services\Betting;

use App\DTOs\BetPurchaseData;
use App\DTOs\BetPurchaseResult;
use App\Exceptions\BetPurchaseConcurrencyException;
use App\Services\LotteryGames\FreeBetFundingAdapter;
use App\Exceptions\BetPurchaseException;
use App\Exceptions\BetPurchaseIdempotencyException;
use App\Exceptions\BetPurchaseValidationException;
use App\Models\Bet;
use App\Models\User;
use App\Services\Finance\Money;
use App\Services\ResponsibleGaming\ResponsibleGamingEnforcementService;

/**
 * The one public entry point for buying a bet.
 *
 * Everything else in Phase 4.3 is reachable only through here. A caller needs no
 * knowledge of wallets, ledgers, locks, risk counters or tickets: it hands over a
 * request and receives either a result or a refusal, and in the refusal case the
 * database is unchanged.
 *
 * THE PIPELINE
 *   request -> forbidden client fields stripped -> exact-arithmetic check ->
 *   idempotency schema check -> replay check -> validation (draw, market, number,
 *   stake, multiplier, payout, risk preview) -> ATOMIC TRANSACTION (wallet lock ->
 *   idempotency recheck -> balance -> risk reservation -> bet -> item -> ticket ->
 *   debit -> ledger verification -> promotion) -> commit
 *
 * WHY THE REPLAY CHECK HAPPENS BOTH BEFORE AND INSIDE THE TRANSACTION
 * Before, because a retry of an already-completed purchase should cost nothing: it does
 * no validation, takes no lock and reads no risk counter, it just returns what was
 * bought. Inside, because the outer check is unlocked and a concurrent identical request
 * may commit in between. And underneath both, the UNIQUE constraint on
 * bets.idempotency_key is the actual guarantee - a database constraint, not a cache
 * entry and not an in-memory flag. A cache-based scheme would fail exactly when it
 * matters most: a cache miss, a cache flush or a second application server would each
 * let the same request debit the player twice.
 *
 * WHAT "IDEMPOTENT" MEANS HERE, PRECISELY
 * Same player, same draw, same client key => the same purchase. The second request
 * creates no bet, no item, no ticket, no financial transaction and no ledger entry, and
 * debits nothing; it returns the first purchase with a Replayed status. Same player,
 * same draw, SAME NUMBER, DIFFERENT client key => a genuinely different purchase, which
 * is created normally. Repeating a number is a legitimate thing a player does; repeating
 * a REQUEST is not. Conflating the two would silently refuse real bets.
 *
 * A key that is reused with a DIFFERENT payload is rejected outright rather than
 * replayed, because returning the first purchase for a different request would tell the
 * caller it bought something it did not ask for.
 *
 * WHAT THIS CLASS REFUSES TO TRUST
 * Wallet, balance, payout rate, potential payout and risk decision are all derived
 * server-side. BetPurchaseData strips those keys from the incoming payload and records
 * that it did, so the attempt is visible rather than silent. There is no parameter
 * anywhere in this phase that lets a caller supply any of them, and no flag that lets a
 * caller skip risk, skip the balance check or force a reservation.
 *
 * WHAT THIS CLASS DOES NOT DO
 * It does not settle. It determines no result, creates no payout, credits no prize and
 * closes no draw. Selling a bet and paying a bet are different phases and share no code
 * path here.
 */
final class BetPurchaseService implements BetAmendmentReplacement
{
    public function __construct(
        private readonly BetPurchaseValidator $validator,
        private readonly BetPurchaseTransactionService $transaction,
        private readonly BetPurchaseIdempotencyService $idempotency,
        private readonly BetPurchaseReplayService $replay,
    ) {}

    /**
     * Buy a bet.
     *
     * @throws BetPurchaseValidationException when the request is refused by the rules
     * @throws BetPurchaseIdempotencyException when the key is unusable, or is reused
     *                                         with a different payload
     * @throws BetPurchaseConcurrencyException when contention could not be resolved
     * @throws BetPurchaseException on any other refusal
     */
    public function purchase(BetPurchaseData $data, ?string $freeBetVoucherId = null): BetPurchaseResult
    {
        // Exact decimal arithmetic is a precondition, not a preference. Without bcmath
        // every amount in the pipeline would silently become approximate, so the
        // purchase refuses to run at all rather than take money inexactly.
        Money::assertExactArithmeticIsAvailable();

        // The database must be able to enforce request-level idempotency. If it cannot,
        // the purchase stops here: a retry would debit twice and nothing would detect it.
        $this->idempotency->assertSchemaSupportsIdempotency();

        $idempotencyKey = $this->idempotency->betKeyFor($data);

        // A completed purchase is returned untouched. No validation, no lock, no risk
        // read, no money.
        $replay = $this->idempotency->resolve($idempotencyKey, $data);

        if ($replay instanceof Bet) {
            // Proven replay: the receipt, the ownership claim, the ticket and the
            // original debit are re-verified under lock before anything is returned.
            // Reading the rows back and calling it a replay would report a purchase
            // that never committed as if it had.
            return $this->replay->forBet($replay);
        }

        // Historical receipts above remain replayable, but a fresh wager is
        // unavailable while the deployment-wide launch gate is closed.
        app(\App\Services\Compliance\RealMoneyGate::class)->assertOpen('bet');

        // RESPONSIBLE GAMING (batch-14): the single fail-closed facade,
        // consumed here before any validation or money movement — the
        // desk's named refusals (SE_ACTIVE_EXCLUSION, RGL_*) surface
        // to the caller unchanged; replays above already returned free.
        $this->assertPlayerMayStake($data);

        $context = $this->validator->validate($data);

        // BATCH 2 (ADDITIVE): OPTIONAL FREE-BET FUNDING.
        //
        // $freeBetVoucherId is null for every caller that existed before Batch 2, and when
        // it is null this method behaves EXACTLY as it did - no extra query, no extra
        // branch, no extra work. That is the whole contract of the addition: a deployment
        // that never sells a digit game cannot tell the difference.
        //
        // When it is NOT null the voucher is spent HERE, once, keyed by this purchase's own
        // idempotency key, so the spend and the bet share one identity: a retried request
        // replays the bet and the voucher lane recognises the same key, and a failed
        // purchase gives the spend back below. Funding therefore has ONE owner (this
        // service) rather than one per caller, which is what stops a second money path
        // appearing beside Batch 1's.
        //
        // The spend happens AFTER validation (a refused request must cost no voucher) and
        // BEFORE the money transaction: the voucher lane may not share this database's
        // transaction, so the compensation below - not a rollback - is what makes it safe.
        $voucherSpend = $this->spendFreeBetVoucher($data, $freeBetVoucherId, $idempotencyKey, $context->stakeMoney()->toString());

        try {
            // A voucher-paid stake is funded inside the purchase transaction (see
            // BetPurchaseTransactionService): the voucher's worth is credited and consumed by
            // the ordinary debit, so the player's cash does not move. For every purchase
            // without a voucher $voucherSpend is null and the call is the one it always was.
            return $this->transaction->execute($context, null, $voucherSpend !== null);
        } catch (BetPurchaseConcurrencyException $exception) {
            if (! $exception->isIdempotentRace()) {
                $this->giveBackFreeBetVoucher($voucherSpend, $idempotencyKey, $exception->getMessage());

                throw $exception;
            }

            // A concurrent identical request committed first. Its purchase is the one
            // that exists, so it is returned. Nothing this attempt did survived: the
            // transaction rolled back before any row was committed.
            // The voucher is NOT given back here, because the identical request that won
            // spent it under the same key and its bet is the one that stands.
            return $this->replayAfterLostRace($idempotencyKey, $data, $exception);
        } catch (\Throwable $exception) {
            $this->giveBackFreeBetVoucher($voucherSpend, $idempotencyKey, $exception->getMessage());

            throw $exception;
        }
    }

    /**
     * Spend an optional free-bet voucher, or report that there was nothing to spend.
     *
     * @return array{voucher_id: string, user_id: int}|null
     *
     * @throws \App\Exceptions\LotteryGameException game_funding_unavailable
     */
    private function spendFreeBetVoucher(BetPurchaseData $data, ?string $freeBetVoucherId, string $idempotencyKey, string $stake): ?array
    {
        if ($freeBetVoucherId === null || trim($freeBetVoucherId) === '') {
            return null;
        }

        $userId = (int) $data->userId;

        $adapter = app(FreeBetFundingAdapter::class);

        // Read-only first: a voucher that cannot fund this bet must be refused before it is
        // touched, and the refusal names the voucher lane's own reason.
        $voucher = $adapter->validateUsable($userId, $freeBetVoucherId);

        // The voucher must cover the stake it is about to pay. The purchase credits exactly
        // the stake as promotional funding, so a voucher worth less than the stake would
        // otherwise let the operator pay more than the voucher is worth. The lane checks
        // this too; it is repeated here because this service is the one that spends.
        $coverage = $adapter->coversStake($voucher, $stake);

        if ($coverage !== null) {
            throw \App\Exceptions\LotteryGameException::fundingUnavailable($coverage, [
                'voucher_id' => $freeBetVoucherId,
                'stake' => $stake,
                'voucher_value' => $voucher['value'] ?? null,
            ]);
        }

        $adapter->consume($userId, $freeBetVoucherId, $idempotencyKey);

        return ['voucher_id' => $freeBetVoucherId, 'user_id' => $userId];
    }

    /**
     * Give a spent voucher back when the bet it funded did not happen.
     *
     * A failure to give it back is LOGGED, not thrown: the purchase has already failed, and
     * replacing that refusal with a different one would tell the caller nothing true. The
     * unreversed voucher is an operator task, and the log line names both keys.
     *
     * @param  array{voucher_id: string, user_id: int}|null  $spend
     */
    private function giveBackFreeBetVoucher(?array $spend, string $idempotencyKey, string $reason): void
    {
        if ($spend === null) {
            return;
        }

        try {
            app(FreeBetFundingAdapter::class)->reverse($spend['user_id'], $spend['voucher_id'], $idempotencyKey);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('bet_purchase.free_bet_voucher_reverse_failed', [
                'voucher_id' => $spend['voucher_id'],
                'user_id' => $spend['user_id'],
                'purchase_reason' => $reason,
                'reverse_reason' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Buy a bet from a raw request payload.
     *
     * The player id is passed separately and explicitly, so it can only come from the
     * authenticated session and never from the payload itself.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws BetPurchaseValidationException
     * @throws BetPurchaseIdempotencyException
     * @throws BetPurchaseConcurrencyException
     * @throws BetPurchaseException
     */
    public function purchaseFromRequest(int $userId, array $payload): BetPurchaseResult
    {
        // A permit is a capability the server mints from a committed refund; it is not a
        // field. Accepting one from a payload would let any client buy a replacement for
        // an amendment that never happened, so the request is refused outright rather
        // than having the key quietly stripped.
        foreach (array_keys($payload) as $key) {
            if (in_array($key, ['permit', 'amendment_permit', 'amendment_id', 'amendment_ownership_id'], true)) {
                throw BetPurchaseException::invariantViolated('An amendment permit cannot be supplied by a client.');
            }
        }

        return $this->purchase(BetPurchaseData::fromRequestArray($userId, $payload));
    }

    /**
     * The replacement leg of an amendment.
     *
     * This is an ordinary purchase — same validation, same risk reservation, same ledger
     * — with one extra fact attached: a permit minted from the amendment ownership row
     * that the original refund created. The permit is never accepted from a request; it
     * is a server-side capability that only the amendment service can mint, and the
     * purchase transaction refuses any purchase that presents one it cannot satisfy.
     *
     * @throws BetPurchaseException
     */
    public function purchaseAmendment(BetPurchaseData $data, BetAmendmentPermit $permit): BetPurchaseResult
    {
        Money::assertExactArithmeticIsAvailable();
        $this->idempotency->assertSchemaSupportsIdempotency();

        $context = $this->validator->validate($data);

        return $this->transaction->execute($context, $permit);
    }

    /**
     * Whether a purchase already exists for a request, without attempting one.
     */
    public function existingPurchaseFor(BetPurchaseData $data): ?BetPurchaseResult
    {
        return $this->replay->forRequest($data);
    }

    /**
     * The derived idempotency key for a request, for reporting and for callers that
     * want to correlate a retry with its original.
     */
    public function idempotencyKeyFor(BetPurchaseData $data): string
    {
        return $this->idempotency->betKeyFor($data);
    }

    /**
     * Return the winner of an idempotency race.
     *
     * @throws BetPurchaseConcurrencyException when the winner cannot be read back
     */
    /**
     * Responsible-gaming enforcement: exclusion blocks play; ceilings
     * (per-act stake + rolling loss) refuse with named codes. The
     * facade NEVER implements money logic — it reads evidence alone.
     */
    private function assertPlayerMayStake(BetPurchaseData $data): void
    {
        /** @var User|null $player */
        $player = User::query()->find($data->userId);

        if ($player instanceof User) {
            app(ResponsibleGamingEnforcementService::class)
                ->assertBetAllowed($player, $data->rawStake);
        }
    }

    private function replayAfterLostRace(
        string $idempotencyKey,
        BetPurchaseData $data,
        BetPurchaseConcurrencyException $exception,
    ): BetPurchaseResult {
        $winner = $this->idempotency->resolve($idempotencyKey, $data);

        if (! $winner instanceof Bet) {
            // The race was lost but no winner is visible. This is re-thrown rather than
            // retried: retrying would risk a second purchase, and inventing a result
            // would report a bet that may not exist.
            throw $exception;
        }

        return $this->replay->forBet($winner);
    }
}
