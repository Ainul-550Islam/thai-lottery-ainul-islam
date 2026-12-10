<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Enums\TransactionType;
use App\Models\Bet;
use App\Models\Deposit;
use App\Models\FinancialTransaction;
use App\Models\Payout;
use App\Models\User;
use App\Models\Withdrawal;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Owner-scoped lookup of one ledger transaction, plus a pointer to the business
 * record behind it.
 *
 * GET /wallet/transactions returns rows with no link to the deposit,
 * withdrawal, payout or bet that produced them, so a transaction-detail screen
 * had nothing to call. This service resolves that link. It returns a kind and
 * the public reference the existing detail endpoints already accept, never an
 * internal id that endpoint would not take.
 *
 * Nothing here writes. Every query is scoped to the member twice: the
 * transaction by user_id, and the related record by user_id again, so a
 * mis-linked row can never surface somebody else's record.
 */
final class WalletTransactionDetailService
{
    /**
     * @return array{transaction: FinancialTransaction, related: array{kind: string, reference: string, status: string|null}|null}|null
     */
    public function findFor(User $member, string $identifier): ?array
    {
        $transaction = FinancialTransaction::query()
            ->where('user_id', $member->getKey())
            ->where(static function (Builder $query) use ($identifier): void {
                if (ctype_digit($identifier)) {
                    $query->orWhere('id', (int) $identifier);
                }

                $query->orWhere('reference_number', $identifier);
            })
            ->first();

        if (! $transaction instanceof FinancialTransaction) {
            return null;
        }

        return [
            'transaction' => $transaction,
            'related' => $this->relatedFor($transaction, (int) $member->getKey()),
        ];
    }

    /**
     * Types without a member-facing detail endpoint (commission, settlement,
     * adjustment, transfer, reversal) return null rather than a guess.
     *
     * @return array{kind: string, reference: string, status: string|null}|null
     */
    private function relatedFor(FinancialTransaction $transaction, int $userId): ?array
    {
        return match ($transaction->type) {
            TransactionType::Deposit => $this->describe('deposit', $this->firstOwned(Deposit::class, $transaction, $userId)),
            TransactionType::Withdrawal => $this->describe('withdrawal', $this->firstOwned(Withdrawal::class, $transaction, $userId)),
            TransactionType::Payout => $this->describe('payout', $this->firstOwned(Payout::class, $transaction, $userId)),
            TransactionType::BetPlacement, TransactionType::BetRefund => $this->describeBet($transaction, $userId),
            default => null,
        };
    }

    /**
     * The business record is matched through the explicit foreign key first and,
     * when the ledger row names it as its polymorphic reference, through that
     * too. Both paths stay inside the member's own rows.
     *
     * @param  class-string<Model>  $modelClass
     */
    private function firstOwned(string $modelClass, FinancialTransaction $transaction, int $userId): ?Model
    {
        $record = $modelClass::query()
            ->where('user_id', $userId)
            ->where(static function (Builder $query) use ($transaction, $modelClass): void {
                $query->where('financial_transaction_id', $transaction->getKey());

                if ($transaction->reference_type === $modelClass && $transaction->reference_id !== null) {
                    $query->orWhere('id', (int) $transaction->reference_id);
                }
            })
            ->orderBy('id')
            ->first();

        return $record instanceof Model ? $record : null;
    }

    /**
     * A bet is linked through the polymorphic reference only: the bet table has
     * no foreign key back to the ledger. The reference column holds either the
     * class name or the short alias "bet".
     *
     * @return array{kind: string, reference: string, status: string|null}|null
     */
    private function describeBet(FinancialTransaction $transaction, int $userId): ?array
    {
        if ($transaction->reference_id === null || ! in_array($transaction->reference_type, [Bet::class, 'bet'], true)) {
            return null;
        }

        $bet = Bet::query()
            ->where('user_id', $userId)
            ->whereKey((int) $transaction->reference_id)
            ->first();

        if (! $bet instanceof Bet) {
            return null;
        }

        // GET /bets/{bet} takes the numeric id or the uuid; prefer the uuid so
        // the app never has to hold a sequential identifier.
        $uuid = $bet->getAttribute('uuid');

        return [
            'kind' => 'bet',
            'reference' => is_string($uuid) && $uuid !== '' ? $uuid : (string) $bet->getKey(),
            'status' => $this->enumValue($bet->getAttribute('status')),
        ];
    }

    /**
     * @return array{kind: string, reference: string, status: string|null}|null
     */
    private function describe(string $kind, ?Model $record): ?array
    {
        if ($record === null) {
            return null;
        }

        $reference = $record->getAttribute('reference_number');

        return [
            'kind' => $kind,
            'reference' => is_string($reference) && $reference !== '' ? $reference : (string) $record->getKey(),
            'status' => $this->enumValue($record->getAttribute('status')),
        ];
    }

    private function enumValue(mixed $value): ?string
    {
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        return $value === null ? null : (string) $value;
    }
}
