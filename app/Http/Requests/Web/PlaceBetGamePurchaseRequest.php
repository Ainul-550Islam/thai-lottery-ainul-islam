<?php

declare(strict_types=1);

namespace App\Http\Requests\Web;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Browser Bet Slip purchase for a digit game (Speed 88, Lao-Hanoi 4D, PCSO 6D).
 *
 * The body is the one the bet slip (resources/js/lottery/bet-slip.js) already posts to the GLO L6 purchase route:
 * `{draw_id, client_key, items: [{market, number, stake}]}`. `market` is the key of the game type the player
 * picked; for a digit game that key is the game's bet type, and the service decides whether it exists.
 *
 * Structure only. The draw is the one the page showed; the lane re-checks for every line that it belongs to the
 * game and still accepts bets, so a stale page cannot bet into a draw that has moved on. Server-owned fields are
 * `prohibited`: a body cannot name its own identity, wallet, payout or multiplier.
 */
final class PlaceBetGamePurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $cap = max(1, (int) config('lottery.bulk.max_items', 50));

        return [
            'draw_id' => ['required', 'integer', 'min:1'],
            'client_key' => ['required', 'string', 'min:8', 'max:128', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'items' => ['required', 'array', 'min:1', 'max:'.$cap],
            'items.*.market' => ['required', 'string', 'max:32'],
            'items.*.number' => ['required', 'string', 'min:1', 'max:16', 'regex:/^[0-9]+$/'],
            'items.*.stake' => ['required', 'string', 'regex:/^\d{1,12}(?:\.\d{1,2})?$/'],

            'user_id' => ['prohibited'],
            'wallet_id' => ['prohibited'],
            'status' => ['prohibited'],
            'multiplier' => ['prohibited'],
            'payout' => ['prohibited'],
            'potential_payout' => ['prohibited'],
            'ticket_number' => ['prohibited'],
            'items.*.user_id' => ['prohibited'],
            'items.*.wallet_id' => ['prohibited'],
            'items.*.status' => ['prohibited'],
            'items.*.multiplier' => ['prohibited'],
            'items.*.payout' => ['prohibited'],
            'items.*.potential_payout' => ['prohibited'],
            'items.*.ticket_number' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'draw_id.required' => (string) trans('player.draw_selection_invalid'),
            'client_key.required' => 'Client idempotency token is required.',
            'items.required' => 'Your bet slip contains no selections.',
            'items.max' => 'This slip has more selections than one slip may carry.',
            'items.*.number.regex' => 'Lottery selections must contain valid numeric digits only.',
        ];
    }

    /**
     * The slip's lines in the lane's vocabulary, in the order they were posted.
     *
     * @return list<array{bet_type: string, number: string, stake: string}>
     */
    public function lines(): array
    {
        $lines = [];

        foreach ((array) $this->validated('items') as $item) {
            $lines[] = [
                'bet_type' => (string) $item['market'],
                'number' => (string) $item['number'],
                'stake' => (string) $item['stake'],
            ];
        }

        return $lines;
    }
}
