<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Services\Player\TicketCenter\TicketShareRules;
use Illuminate\Foundation\Http\FormRequest;

/** POST /api/v1/player/tickets/{ticket}/share: the optional lifetime of the new link, in whole days. */
final class PlayerTicketShareRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['days' => ['nullable', 'integer', 'between:'.TicketShareRules::MIN_TTL_DAYS.','.TicketShareRules::MAX_TTL_DAYS]];
    }
}
