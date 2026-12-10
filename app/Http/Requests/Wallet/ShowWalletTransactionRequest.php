<?php

declare(strict_types=1);

namespace App\Http\Requests\Wallet;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the {transaction} segment of GET /wallet/transactions/{transaction}.
 *
 * The segment is either the numeric ledger id or the transaction reference
 * number, the same two forms the deposit and withdrawal detail routes accept.
 * The route constraint already limits the character set; validating here as
 * well keeps the rule next to the other wallet requests and turns an
 * out-of-contract value into a normal 422 instead of a lookup.
 */
final class ShowWalletTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $segment = $this->route('transaction');

        if (is_string($segment) || is_int($segment)) {
            $this->merge(['transaction' => (string) $segment]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'transaction' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.:\-]+$/'],
            'user_id' => ['prohibited'],
            'wallet_id' => ['prohibited'],
        ];
    }

    public function identifier(): string
    {
        return trim((string) $this->validated('transaction'));
    }
}
