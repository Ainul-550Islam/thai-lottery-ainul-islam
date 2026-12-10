<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public shape of the member betting-analytics payload.
 *
 * The service builds the figures; this resource only pins the response
 * contract: exactly these top-level keys, so an internal field added to the
 * service result later cannot leak into the API by accident.
 */
final class BettingAnalyticsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $payload */
        $payload = (array) $this->resource;

        return [
            'currency' => (string) ($payload['currency'] ?? ''),
            'range' => $payload['range'] ?? [],
            'totals' => $payload['totals'] ?? [],
            'series' => $payload['series'] ?? [],
            'generated_at' => (string) ($payload['generated_at'] ?? ''),
        ];
    }
}
