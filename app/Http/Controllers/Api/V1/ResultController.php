<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Responses\ApiResponse;
use App\Services\Lottery\BingoLotteryResultService;
use App\Services\Lottery\NationalLotteryResultService;
use App\Services\Lottery\PcsoLotteryResultService;
use App\Services\Lottery\WeeklyLotteryResultService;
use App\Services\Lottery\GloResultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Universal Lottery Result API Controller.
 *
 * Provides standardized, provenance-tagged results across all lottery lanes.
 */
class ResultController
{
    public function __construct(
        private readonly NationalLotteryResultService $national,
        private readonly WeeklyLotteryResultService $weekly,
        private readonly BingoLotteryResultService $bingo,
        private readonly PcsoLotteryResultService $pcso,
        private readonly GloResultService $glo,
    ) {
    }

    /**
     * Retrieve the latest published result for a given lottery lane.
     */
    public function latest(string $lane): JsonResponse
    {
        $laneKey = strtolower(trim($lane));

        return match ($laneKey) {
            'national' => $this->formatResult($this->national->currentResult(), 'national'),
            'weekly' => $this->formatResult($this->weekly->currentResult(), 'weekly'),
            'bingo', 'mega' => $this->formatResult($this->bingo->currentResult(), 'bingo'),
            'pcso' => $this->formatResult($this->pcso->currentResult(), 'pcso'),
            default => ApiResponse::error('unsupported_lane', "Lottery lane [{$laneKey}] is not supported.", 404),
        };
    }

    /**
     * Wrap a lane's public projection in the universal envelope.
     *
     * All four lanes answer currentResult() with the same projection shape
     * (ProvidesCurrentResult), so one formatter serves them all. A lane with no
     * published draw has no `draw` and answers 404, as before. A draw that exists
     * but published no numbers is still a draw: it is returned with its own
     * status (RESULT_UNAVAILABLE) instead of being reported as missing.
     *
     * @param  array<string, mixed>  $projection
     */
    private function formatResult(array $projection, string $lane): JsonResponse
    {
        $draw = $projection['draw'] ?? null;

        if (($projection['available'] ?? false) !== true || ! is_array($draw)) {
            return ApiResponse::error('result_not_found', "No published result found for [{$lane}].", 404);
        }

        $date = $draw['date'] ?? null;
        $numbers = $projection['numbers'] ?? null;

        return ApiResponse::success([
            'lane' => $lane,
            'status' => $projection['status'] ?? null,
            'draw_date' => is_array($date) ? ($date['iso'] ?? null) : null,
            'first_prize' => is_array($numbers) ? ($numbers['first_prize'] ?? null) : null,
            'result_data' => $projection,
        ], "Latest [{$lane}] result retrieved successfully.");
    }
}
