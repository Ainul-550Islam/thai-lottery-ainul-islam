<?php

declare(strict_types=1);

namespace App\Http\Controllers\Player;

use App\Exceptions\BetPurchaseException;
use App\Exceptions\LotteryGameException;
use App\Http\Requests\Web\PlaceBetGamePurchaseRequest;
use App\Http\Support\GameErrorStatus;
use App\Services\LotteryGames\GameSlipPlacementService;
use App\Services\PlaceBet\PlaceBetRefusalText;
use App\Support\PlaceBet\Games;
use Illuminate\Http\JsonResponse;

/**
 * Authenticated browser Bet Slip purchase for a digit game: POST /bet/{game}/purchase.
 *
 * The digit-game counterpart of Web\BetPurchaseController, with the same JSON envelope so the one bet slip script
 * (resources/js/lottery/bet-slip.js) buys on every game page: `{success, message, data: {report}, meta, report}`,
 * 201 for a slip that bought something, 200 for a full replay, 422 for a slip where every line was refused.
 *
 * It delegates entirely to GameSlipPlacementService, which buys each line through the lane's own audited placement
 * (the nine gates, the liability reservation, the wallet debit through the existing purchase pipeline, the
 * attribution row), so a browser purchase writes exactly what POST /api/v1/games/{code}/bets writes. Nothing here
 * validates a number, checks a gate, reads a wallet or computes a payout.
 *
 * Identity is the session's: the request has no user field, and the player id comes from the authenticated user.
 */
final class PlaceBetGamePurchaseController
{
    public function __construct(private readonly GameSlipPlacementService $slips) {}

    public function store(PlaceBetGamePurchaseRequest $request, string $game): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            return response()->json([
                'success' => false,
                'message' => (string) trans('player.auth_required_bet'),
            ], 401);
        }

        $code = Games::all()[$game]['lottery_game'] ?? null;

        if ($code === null) {
            abort(404);
        }

        $validated = $request->validated();

        try {
            $report = $this->slips->place(
                (int) $user->getKey(),
                $code,
                (int) $validated['draw_id'],
                $request->lines(),
                (string) $validated['client_key'],
            );
        } catch (LotteryGameException $e) {
            return response()->json([
                'success' => false,
                'message' => PlaceBetRefusalText::forLaneRefusal($e->errorCode(), $e->getMessage()),
            ], GameErrorStatus::for($e->errorCode()));
        } catch (BetPurchaseException) {
            return response()->json([
                'success' => false,
                'message' => (string) trans('player.bet_slip_refused'),
            ], 422);
        }

        $report = PlaceBetRefusalText::forBrowser($report);

        if ($report['refused'] > 0 && $report['purchased'] === 0 && $report['replayed'] === 0) {
            $firstRefusal = null;

            foreach ($report['items'] as $item) {
                if ($item['outcome'] === 'refused' && ! empty($item['reason'])) {
                    $firstRefusal = $item['reason'];
                    break;
                }
            }

            return response()->json([
                'success' => false,
                'message' => $firstRefusal ?? (string) trans('player.bet_slip_refused'),
                'report' => $report,
            ], 422);
        }

        $isFullReplay = $report['replayed'] > 0 && $report['purchased'] === 0;

        if ($report['refused'] > 0) {
            $message = (string) trans('placebet.slip_partial', [
                'accepted' => $report['purchased'] + $report['replayed'],
                'refused' => $report['refused'],
            ]);
        } else {
            $message = $isFullReplay
                ? (string) trans('player.bet_slip_replayed')
                : (string) trans('player.bet_slip_accepted');
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => ['report' => $report],
            'meta' => ['replayed' => $isFullReplay, 'draw_id' => $report['draw_id'], 'game_code' => $report['game_code']],
            'report' => $report,
        ], $isFullReplay ? 200 : 201);
    }
}
