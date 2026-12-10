<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Registers (or refreshes) the device push token of the authenticated member.
 *
 * Same token rules as the web surface (16..4096 characters, platform
 * web|android|ios, provider fcm|onesignal). Unlike the web form, the platform
 * is required: an app always knows what it is running on, and a silent "web"
 * default would mislabel every Android and iOS device.
 */
final class RegisterPushTokenRequest extends FormRequest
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
            'platform' => ['required', 'string', 'in:web,android,ios'],
            'provider' => ['nullable', 'string', 'in:fcm,onesignal'],
            'locale' => ['nullable', 'string', 'max:8'],
            // The owner is the authenticated member, never a request field.
            'user_id' => ['prohibited'],
        ];
    }
}
