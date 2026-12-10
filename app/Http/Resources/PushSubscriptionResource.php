<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PushSubscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Member-facing shape of a registered push subscription.
 *
 * The token and its hash are deliberately absent: the device already has the
 * token, and echoing a credential back only widens what a log line can leak.
 *
 * @mixin PushSubscription
 */
final class PushSubscriptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PushSubscription $subscription */
        $subscription = $this->resource;

        return [
            'id' => (int) $subscription->getKey(),
            'provider' => (string) $subscription->provider,
            'platform' => (string) $subscription->platform,
            'locale' => $subscription->locale === null ? null : (string) $subscription->locale,
            'is_active' => (bool) $subscription->is_active,
            'last_seen_at' => $subscription->last_seen_at?->toIso8601String(),
        ];
    }
}
