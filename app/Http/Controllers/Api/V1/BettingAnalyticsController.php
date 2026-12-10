<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\BettingAnalyticsRequest;
use App\Http\Resources\BettingAnalyticsResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\Home\PlayerBettingAnalyticsService;
use Illuminate\Http\JsonResponse;

/**
 * GET /me/analytics/betting: the authenticated member's own betting trend.
 *
 * Read-only and strictly self-scoped; the member is always the token owner and
 * the request refuses a user_id outright. For lifetime and "right now" numbers
 * the existing /me/dashboard-summary stays the source; this endpoint is the
 * time axis it lacks.
 */
final class BettingAnalyticsController
{
    public function __construct(
        private readonly PlayerBettingAnalyticsService $analytics,
    ) {}

    public function show(BettingAnalyticsRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $payload = $this->analytics->forMember(
            $member,
            $request->fromDate(),
            $request->toDate(),
            $request->seriesInterval(),
            $request->currency(),
        );

        return ApiResponse::success(
            (new BettingAnalyticsResource($payload))->resolve($request),
            'Betting analytics retrieved.',
        );
    }
}
