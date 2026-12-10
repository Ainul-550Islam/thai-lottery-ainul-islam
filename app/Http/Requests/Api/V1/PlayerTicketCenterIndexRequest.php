<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Services\Player\TicketCenter\PlayerTicketCenterService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /v1/player/tickets?tab=&range=&page=&per_page=&q=
 *
 * resources/js/gold-tickets.js sends `tab` (including "verification" for the verification page), and
 * forwards range / page / q from the page URL.
 *
 * `range` is accepted as any string and resolved by TicketCenterRange::from(), which maps an unknown
 * value to the default - the same leniency layouts/tickets.blade.php has - so a hand-edited URL cannot
 * turn into an error banner or into an unbounded query.
 *
 * `q` is the header search box (ticket number, draw number, a selected number or a draw date such as 16/11/2025 or
 * 16 Nov 2025). It is sanitised, not rejected: a stray character in the search box must not make the whole page
 * fail with a 422. Letters, digits, space . _ - / , survive; the term only ever reaches SQL as a bound value.
 */
final class PlayerTicketCenterIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $raw = $this->query('q');
        $clean = is_string($raw) ? preg_replace('/[^\p{L}\p{N} ._\-\/,]+/u', '', $raw) : null;
        $clean = $clean === null ? '' : mb_substr(trim($clean), 0, 40);

        $this->merge(['q' => $clean === '' ? null : $clean]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tab' => ['nullable', 'string', 'in:'.implode(',', PlayerTicketCenterService::tabs())],
            'range' => ['nullable', 'string'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.PlayerTicketCenterService::MAX_PER_PAGE],
            'q' => ['nullable', 'string', 'max:40'],
        ];
    }
}
