<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Responses\ApiResponse;
use App\Services\DrawsResults\DrawsHistoryService;
use App\Services\DrawsResults\History\HistoryLimits;
use App\Services\DrawsResults\History\HistoryQuery;
use App\Services\DrawsResults\History\HistoryUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/draws-results/history       (token, for the mobile app and other clients)
 * GET /draws-results/history/data         (session, for the Results History page)
 *
 * One page of one lottery's published draws, newest first:
 *   lottery   glo | s88 | lao | pcso        (default glo)
 *   month     YYYY-MM                       (shorthand for the whole month)
 *   from, to  YYYY-MM-DD, inclusive         (Asia/Bangkok business dates)
 *   page, per_page
 *
 * READ-ONLY, AND EVERYTHING IS VALIDATED
 * HistoryQuery refuses bad input field by field (422 with the messages) and bounds the
 * window, the span and the page size, so no request can ask for an unbounded read. The
 * visibility of each row is decided inside the lane's reader, never here.
 */
final class DrawsHistoryController
{
    public function __construct(private readonly DrawsHistoryService $history) {}

    public function index(Request $request): JsonResponse
    {
        $limits = HistoryLimits::fromConfig(
            (array) config('draws_results.history', []),
            (string) config('draws_results.timezone', 'Asia/Bangkok'),
        );

        [$query, $errors] = HistoryQuery::parse($request->query(), $limits, CarbonImmutable::now());

        if ($query === null) {
            return ApiResponse::error('validation_failed', 'The request has invalid parameters.', 422, ['fields' => $errors]);
        }

        try {
            $page = $this->history->page($query);
        } catch (HistoryUnavailable) {
            return ApiResponse::error('history_unavailable', 'Results history is temporarily unavailable.', 503);
        }

        return ApiResponse::success($page->toArray(), 'Results history')
            ->header('Cache-Control', 'no-store');
    }
}
