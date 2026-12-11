<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Structural validation shared by the two slip endpoints of the digit-game API:
 *
 *   POST /api/v1/games/{code}/bets/bulk/quote   price a slip, buy nothing
 *   POST /api/v1/games/{code}/bets/bulk         buy a slip
 *
 * A slip is a list of the SAME one-selection shape POST /api/v1/games/{code}/bets already takes
 * (`bet_type`, `number`, `stake`), so a client that can place one bet can place a slip without learning a
 * second vocabulary. As there, only the structure is checked here; whether the bet type exists, whether the
 * number has the right width, whether the stake is inside the game's bounds and whether the game may be sold
 * are the lane's decisions, re-checked per line by the placement.
 *
 * THERE IS NO `user_id`, `status`, `payout`, `multiplier` OR `market_key` FIELD
 * They are `prohibited`, so a crafted body cannot name its own identity, payout or settlement market. The
 * player is taken from the authenticated request only.
 */
abstract class GameSlipRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>|string>
     */
    protected function itemRules(): array
    {
        $cap = max(1, (int) config('lottery.bulk.max_items', 50));

        return [
            'items' => ['required', 'array', 'min:1', 'max:'.$cap],
            'items.*.bet_type' => ['required', 'string', 'max:32'],
            'items.*.number' => ['required', 'string', 'max:16', 'regex:/^\d+$/'],
            'items.*.stake' => ['required', 'string', 'max:24', 'regex:/^\d{1,18}(\.\d{1,2})?$/'],

            'user_id' => ['prohibited'],
            'wallet_id' => ['prohibited'],
            'status' => ['prohibited'],
            'multiplier' => ['prohibited'],
            'payout' => ['prohibited'],
            'potential_payout' => ['prohibited'],
            'market_key' => ['prohibited'],
            'items.*.user_id' => ['prohibited'],
            'items.*.wallet_id' => ['prohibited'],
            'items.*.status' => ['prohibited'],
            'items.*.multiplier' => ['prohibited'],
            'items.*.payout' => ['prohibited'],
            'items.*.potential_payout' => ['prohibited'],
            'items.*.market_key' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'A slip must contain at least one selection.',
            'items.max' => 'This slip has more selections than one slip may carry.',
            'items.*.number.regex' => 'A selection must be sent as a digit string so leading zeros survive.',
            'items.*.stake.regex' => 'A stake must be sent as a decimal string with at most two decimal places.',
        ];
    }

    /**
     * The slip's lines, in the order they were sent.
     *
     * @return list<array{bet_type: string, number: string, stake: string}>
     */
    public function lines(): array
    {
        $lines = [];

        foreach ((array) $this->input('items', []) as $item) {
            $item = (array) $item;

            $lines[] = [
                'bet_type' => (string) ($item['bet_type'] ?? ''),
                'number' => (string) ($item['number'] ?? ''),
                'stake' => (string) ($item['stake'] ?? ''),
            ];
        }

        return $lines;
    }
}
