<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

/**
 * Structural validation for POST /api/v1/games/{code}/bets/bulk/quote.
 *
 * Only the lines: a quote reserves nothing and spends nothing, so it needs no idempotency key and no draw.
 */
final class QuoteGameSlipRequest extends GameSlipRequest
{
    /**
     * @return array<string, list<mixed>|string>
     */
    public function rules(): array
    {
        return $this->itemRules();
    }
}
