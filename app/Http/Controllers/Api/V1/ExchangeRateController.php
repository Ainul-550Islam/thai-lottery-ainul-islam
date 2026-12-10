<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Responses\ApiResponse;
use App\Services\Wallet\ExchangeRateService;
use Illuminate\Http\JsonResponse;

/**
 * Informational exchange rates for the Convert & Transfer Center — read-only.
 *
 * These are reference rates for display. No wallet conversion or transfer ever applies them, and this
 * endpoint never answers with a rate it did not get from the configured provider: no rate means a 503.
 */
final class ExchangeRateController
{
    public function __construct(private readonly ExchangeRateService $rates)
    {
    }

    public function index(): JsonResponse
    {
        $snapshot = $this->rates->snapshot();

        if ($snapshot === null) {
            return ApiResponse::error(
                code: 'exchange_rates_unavailable',
                message: 'Exchange rates are not available right now.',
                status: 503,
            );
        }

        return ApiResponse::success(
            data: [
                'base' => $snapshot['base'],
                'rates' => $snapshot['rates'],
                'updated_at' => $snapshot['updated_at'],
                'source' => $snapshot['source'],
                'label' => $snapshot['label'],
            ] + (($snapshot['stale'] ?? false) ? ['stale' => true] : []),   // only when the feed is down and the last real rate is shown
            message: 'Exchange rates retrieved successfully.',
        );
    }
}
