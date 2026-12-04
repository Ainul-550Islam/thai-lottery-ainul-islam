<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Responses\ApiResponse;
use App\Services\DrawsResults\DrawsResultsStateService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * GET /api/v1/draws-results          (token, for the mobile app and other clients)
 * GET /draws-results/state           (session, for the player page's own refresh)
 *
 * Both routes land here and return the same envelope, because both serve the same
 * state: the latest published results of GLO L6, Speed 88, Lao-Hanoi 4D and PCSO
 * 6D, the next draw of each lottery that has a schedule, the draw days for the
 * calendar, and the live-stream URL the platform accepted.
 *
 * READ-ONLY. This controller has no write path and takes no input: there is no
 * query parameter to validate and nothing a caller can use to ask for an
 * unpublished result. What is public is decided inside the lanes (see the
 * readers); this class only serialises it.
 *
 * It sits behind the same authentication floor as the digit-game results feed it
 * draws on (that feed is served only to signed-in players), so the aggregate is
 * never more exposed than its parts.
 */
final class DrawsResultsController
{
    public function __construct(private readonly DrawsResultsStateService $state) {}

    public function state(): JsonResponse
    {
        try {
            $payload = $this->state->state();
        } catch (Throwable $e) {
            report($e);

            return ApiResponse::error(
                'draws_results_unavailable',
                'Draws and results are temporarily unavailable.',
                503,
            );
        }

        // The state is cached server-side for a few seconds; a browser or proxy
        // must not add a second cache on top of it, or a fresh result would wait
        // for two timers.
        return ApiResponse::success($payload, 'Draws and results')
            ->header('Cache-Control', 'no-store');
    }
}
