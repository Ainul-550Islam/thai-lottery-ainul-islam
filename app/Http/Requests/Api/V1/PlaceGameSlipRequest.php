<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

/**
 * Structural validation for POST /api/v1/games/{code}/bets/bulk.
 *
 *   idempotency_key  the key of the WHOLE slip. Every line's own key is derived from it, the line's position and
 *                    the line itself, so re-sending the same slip replays the lines that were already bought and
 *                    buys only the rest. Required, and the same minimum length as a single placement's key.
 *   draw_id          optional. Omitted means "the draw that is open now", resolved once for the whole slip. An
 *                    explicit id is honoured only while that draw still accepts bets.
 */
final class PlaceGameSlipRequest extends GameSlipRequest
{
    /**
     * @return array<string, list<mixed>|string>
     */
    public function rules(): array
    {
        return $this->itemRules() + [
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128'],
            'draw_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return parent::messages() + [
            'idempotency_key.required' => 'A slip must carry an idempotency key so a retry cannot buy twice.',
            'idempotency_key.min' => 'An idempotency key must be at least 8 characters so distinct requests cannot collide.',
        ];
    }

    /**
     * The draw the slip is for; 0 means the draw that is open now.
     */
    public function drawId(): int
    {
        return (int) $this->input('draw_id', 0);
    }
}
