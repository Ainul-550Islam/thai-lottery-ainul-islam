<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Revokes one device push token of the authenticated member (logout, uninstall,
 * notification opt-out). The token is a body field, not a URL segment, so it
 * never lands in access logs.
 */
final class RevokePushTokenRequest extends FormRequest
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
        return [
            'token' => ['required', 'string', 'min:16', 'max:4096'],
            'user_id' => ['prohibited'],
        ];
    }
}
