<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Redeems a promo coupon code for the authenticated member.
 *
 * The code is the only caller-controlled input. Normalisation, format checks,
 * activity window, usage limits and the wallet credit all live in
 * CouponRedemptionService; this request only bounds the raw string (same 32
 * character ceiling as the web form) and refuses every field that could try to
 * steer the credit.
 */
final class RedeemCouponRequest extends FormRequest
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
            'code' => ['required', 'string', 'max:32'],
            'user_id' => ['prohibited'],
            'wallet_id' => ['prohibited'],
            'amount' => ['prohibited'],
            'currency' => ['prohibited'],
        ];
    }

    public function code(): string
    {
        return (string) $this->validated('code');
    }
}
