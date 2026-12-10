<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PromoCouponRedemption;
use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Member-facing shape of one coupon redemption.
 *
 * Money is a plain decimal string (the model casts granted_amount to
 * decimal:2), never a float. The wallet, ledger-transaction and idempotency
 * identifiers, and the client IP recorded at redemption time, stay internal.
 *
 * @mixin PromoCouponRedemption
 */
final class PromoCouponRedemptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PromoCouponRedemption $redemption */
        $redemption = $this->resource;

        // The coupon row can be gone (deleted by an operator) while the
        // redemption history must stay readable, so both fields are nullable.
        $coupon = $redemption->relationLoaded('coupon') ? $redemption->coupon : null;
        $currency = $redemption->currency;

        return [
            'id' => (int) $redemption->getKey(),
            'coupon_code' => $coupon === null ? null : (string) $coupon->code,
            'coupon_title' => $coupon === null ? null : (string) $coupon->title,
            'granted_amount' => (string) $redemption->granted_amount,
            'currency' => $currency instanceof BackedEnum ? (string) $currency->value : (string) $currency,
            'redeemed_at' => $redemption->redeemed_at?->toIso8601String(),
        ];
    }
}
