<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BetPurchaseException;
use App\Exceptions\LotteryGameException;
use App\Http\Controllers\Api\V1\Concerns\RendersGameResponses;
use App\Http\Requests\Api\V1\PlaceGameSlipRequest;
use App\Http\Requests\Api\V1\QuoteGameSlipRequest;
use App\Http\Responses\ApiResponse;
use App\Services\LotteryGames\GameSlipPlacementService;
use Illuminate\Http\JsonResponse;

/**
 * The slip side of the digit-game API: price a slip, and buy it.
 *
 * It is the multi-line counterpart of GameBetController and is as thin: it reads the validated request, takes the
 * player id from the AUTHENTICATED request only, calls GameSlipPlacementService and maps the result or the refusal
 * to a response with the same helpers (RendersGameResponses) the single-bet endpoints use. It does no digit
 * validation, no gate check, no liability or wallet work and no payout arithmetic: every line is priced and bought
 * by the lane's own single placement, which owns all of that.
 *
 * WHAT A SLIP RESPONSE MEANS
 *   201  at least one line was bought now; `data.items[].outcome` says which, and which were refused and why.
 *   200  every line was a replay of a line already bought (the same slip sent again).
 *   422  `game_slip_refused`: every line was refused; `details.report` says why, line by line.
 * A slip is NOT atomic. Each line is its own audited placement, so a slip where some lines are refused is a
 * successful response with refusals in it, exactly as the existing bulk purchase reports one. The report's
 * `purchased`, `replayed` and `refused` counts add up to `requested`.
 */
final class GameSlipController
{
    use RendersGameResponses;

    public function __construct(private readonly GameSlipPlacementService $slips) {}

    /**
     * POST /api/v1/games/{code}/bets/bulk/quote
     *
     * Prices every line. Never reserves, never spends: a quote that had a side effect would be a purchase nobody
     * asked for.
     */
    public function quote(QuoteGameSlipRequest $request, string $code): JsonResponse
    {
        try {
            $quote = $this->slips->quote($code, $request->lines(), $this->userId($request));
        } catch (LotteryGameException $e) {
            return $this->gameError($e);
        } catch (BetPurchaseException $e) {
            return $this->slipError($e);
        }

        return $this->gameSuccess(
            $quote,
            $quote['refused'] === 0 ? 'Slip priced.' : 'Slip priced with unavailable lines.',
            200,
            ['expires_with_the_draw' => true],
        );
    }

    /**
     * POST /api/v1/games/{code}/bets/bulk
     */
    public function store(PlaceGameSlipRequest $request, string $code): JsonResponse
    {
        try {
            $report = $this->slips->place(
                $this->userId($request),
                $code,
                $request->drawId(),
                $request->lines(),
                (string) $request->input('idempotency_key'),
            );
        } catch (LotteryGameException $e) {
            return $this->gameError($e);
        } catch (BetPurchaseException $e) {
            return $this->slipError($e);
        }

        if ($report['refused'] > 0 && $report['purchased'] === 0 && $report['replayed'] === 0) {
            return ApiResponse::error(
                'game_slip_refused',
                'Every line of the slip was refused; nothing was bought.',
                422,
                ['report' => $report],
            );
        }

        $isFullReplay = $report['replayed'] > 0 && $report['purchased'] === 0;

        return $this->gameSuccess(
            $report,
            $isFullReplay ? 'Slip already placed.' : 'Slip placed.',
            $isFullReplay ? 200 : 201,
            ['draw_id' => $report['draw_id'], 'game_code' => $report['game_code'], 'replayed' => $isFullReplay],
        );
    }

    /**
     * A refusal of the slip as a whole (an empty slip, or more lines than one slip may carry).
     */
    private function slipError(BetPurchaseException $exception): JsonResponse
    {
        return ApiResponse::error(
            $exception->errorCode() ?? 'bet_refused',
            $exception->getMessage(),
            422,
            $exception->context(),
        );
    }

    /**
     * The authenticated player's id.
     *
     * The route group guarantees an authenticated user; the fallback of 0 exists only so this method has a total
     * signature, and a 0 reaches the placement service, which refuses it through the purchase lane rather than
     * guessing an identity.
     */
    private function userId(QuoteGameSlipRequest|PlaceGameSlipRequest $request): int
    {
        $user = $request->user();

        return $user === null ? 0 : (int) $user->getKey();
    }
}
