<?php

declare(strict_types=1);

namespace App\Services\LotteryGames;

use App\DTOs\LotteryGames\DigitBetSelection;
use App\Enums\Currency;
use App\Exceptions\BetPurchaseException;
use App\Exceptions\LotteryGameException;
use App\Models\Bet;

/**
 * Buy or price a whole Place Bet slip of one digit game.
 *
 * WHY THIS CLASS HAS NO MONEY LOGIC OF ITS OWN
 * Every line is bought by GameBetPlacementService::place(), the lane's single audited placement: the nine
 * gates, the liability reservation, the wallet debit through the existing purchase pipeline, the
 * attribution row and the compensation on failure all happen there, once per line, exactly as they do for
 * POST /api/v1/games/{code}/bets. This service decides only WHICH calls to make: which draw the whole slip
 * belongs to, and in what order. The loop itself, the derived per-line idempotency keys and the partial
 * success rule are GameSlipRunner's, which has no dependency on how a line is bought.
 *
 * ONE DRAW FOR THE WHOLE SLIP
 * When the caller names no draw the open draw is resolved ONCE, here, and every line is placed into it. If
 * each line resolved "the open draw" for itself, a draw that closed halfway through the slip would send the
 * remaining lines into the next draw without the player ever having chosen it. A named draw is passed
 * through and is still checked by the placement for every line: it must belong to the game and still be
 * accepting bets, so a stale page cannot bet into a draw that has moved on.
 */
final class GameSlipPlacementService
{
    public function __construct(
        private readonly GameBetPlacementService $placement,
        private readonly GameRegistry $registry,
        private readonly UpcomingDrawsService $upcoming,
    ) {}

    /**
     * Price every line of a slip without buying anything.
     *
     * @param  list<array{bet_type: string, number: string, stake: string}>  $lines
     * @return array<string, mixed> see GameSlipRunner::quote()
     *
     * @throws LotteryGameException game_unknown
     * @throws BetPurchaseException an empty slip, or more lines than the slip cap
     */
    public function quote(string $gameCode, array $lines, ?int $userId = null): array
    {
        $this->assertDeclared($gameCode);

        return $this->runner($userId ?? 0)->quote($gameCode, $lines);
    }

    /**
     * Buy a slip. A $drawId of 0 means the draw that is open now, resolved once for the whole slip.
     *
     * @param  list<array{bet_type: string, number: string, stake: string}>  $lines
     * @return array<string, mixed> see GameSlipRunner::place()
     *
     * @throws LotteryGameException game_unknown, or game_not_sellable when no draw is accepting bets
     * @throws BetPurchaseException an empty slip, or more lines than the slip cap
     */
    public function place(int $userId, string $gameCode, int $drawId, array $lines, string $clientKey): array
    {
        $this->assertDeclared($gameCode);

        $slipDrawId = $drawId > 0 ? $drawId : (int) $this->upcoming->drawForPlacement($gameCode)->getKey();

        return $this->withBetNumbers($this->runner($userId)->place($gameCode, $slipDrawId, $lines, $clientKey));
    }

    private function runner(int $userId): GameSlipRunner
    {
        $currency = config('lottery.currencies.default', 'THB');

        return new GameSlipRunner(
            place: fn (string $gameCode, string $betType, string $number, string $stake, int $drawId, string $key): array => $this->placement->place(
                $userId,
                new DigitBetSelection($gameCode, $betType, $number, $stake),
                $drawId,
                $key,
            ),
            quote: fn (string $gameCode, string $betType, string $number, string $stake): array => $this->placement->quote(
                $gameCode,
                $betType,
                $number,
                $stake,
                null,
                null,
                $userId > 0 ? $userId : null,
            ),
            maxLines: max(1, (int) config('lottery.bulk.max_items', 50)),
            currency: is_string($currency) ? $currency : Currency::THB->value,
        );
    }

    /**
     * The lane's placement receipt carries the bet id but not the bet number a player sees under My Bets, so
     * the numbers of the lines that were bought are read back in one query.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function withBetNumbers(array $report): array
    {
        $betIds = [];

        foreach ($report['items'] as $item) {
            if ($item['bet_id'] !== null) {
                $betIds[] = $item['bet_id'];
            }
        }

        if ($betIds === []) {
            return $report;
        }

        $numbers = Bet::query()->whereKey($betIds)->pluck('bet_number', 'id');

        foreach ($report['items'] as $position => $item) {
            if ($item['bet_id'] !== null && $numbers->has($item['bet_id'])) {
                $report['items'][$position]['bet_number'] = (string) $numbers->get($item['bet_id']);
            }
        }

        return $report;
    }

    /**
     * @throws LotteryGameException game_unknown
     */
    private function assertDeclared(string $gameCode): void
    {
        if (! $this->registry->declares($gameCode)) {
            throw LotteryGameException::unknownGame($gameCode);
        }
    }
}
