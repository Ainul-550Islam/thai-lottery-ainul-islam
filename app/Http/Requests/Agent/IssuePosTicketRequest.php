<?php

declare(strict_types=1);

namespace App\Http\Requests\Agent;

use App\Services\Agent\AgentPosTicketIssuanceService;
use Illuminate\Foundation\Http\FormRequest;

class IssuePosTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            // The agent is the caller's own agent account. A terminal may still send
            // an id; it is verified against the caller and never used to pick
            // another agent's wallet.
            'agent_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'draw_id' => ['required', 'regex:/\A\d{1,18}\z/'],
            // One key per sale attempt: a retry with the same key replays the sale.
            'idempotency_key' => ['required', 'string', 'regex:/\A[A-Za-z0-9._:-]{8,64}\z/'],
            'entries' => ['required', 'array', 'min:1', 'max:50'],
            'entries.*.number' => ['required', 'string', 'max:6', 'regex:/\A\d{1,6}\z/'],
            'entries.*.bet_type' => ['required', 'string', 'in:'.implode(',', array_keys(AgentPosTicketIssuanceService::MARKET_BY_BET_TYPE))],
            'entries.*.amount' => ['required', 'numeric', 'min:1.00', 'max:100000.00', 'regex:/\A\d+(\.\d{1,2})?\z/'],
        ];
    }
}
