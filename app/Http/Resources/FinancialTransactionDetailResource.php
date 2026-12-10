<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\FinancialTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Detail shape of one ledger transaction.
 *
 * It is the list shape (FinancialTransactionResource, reused as-is so the two
 * can never drift) plus the reversal state and a "related" pointer:
 *
 *   related = { kind: deposit|withdrawal|payout|bet, reference, status } | null
 *
 * "reference" is the identifier the matching detail endpoint accepts
 * (/deposits/{reference}, /withdrawals/{reference}, /payouts/{reference},
 * /bets/{reference}). The list resource itself is left untouched so existing
 * clients keep receiving exactly the fields they already rely on.
 *
 * "Reversed" is the model's own answer (FinancialTransaction::isReversed()), so
 * this resource and every other reader of the ledger agree on it.
 *
 * @mixin FinancialTransaction
 */
final class FinancialTransactionDetailResource extends JsonResource
{
    /** @var array{kind: string, reference: string, status: string|null}|null */
    private ?array $related = null;

    /**
     * @param  array{kind: string, reference: string, status: string|null}|null  $related
     */
    public function withRelated(?array $related): self
    {
        $this->related = $related;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var FinancialTransaction $transaction */
        $transaction = $this->resource;

        return array_merge(
            (new FinancialTransactionResource($transaction))->resolve($request),
            [
                'is_reversed' => $transaction->isReversed(),
                'reversed_at' => $transaction->reversed_at?->toIso8601String(),
                'related' => $this->related,
            ],
        );
    }
}
