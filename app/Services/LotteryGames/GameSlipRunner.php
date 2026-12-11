<?php

declare(strict_types=1);

namespace App\Services\LotteryGames;

use App\Exceptions\BetDomainException;
use App\Exceptions\BetPurchaseException;
use App\Exceptions\FinancialException;
use App\Exceptions\LotteryGameException;
use Closure;

/**
 * THE SLIP LOGIC OF THE DIGIT-GAME LANE, WITH NO DEPENDENCY ON HOW A LINE IS BOUGHT.
 *
 * The lane places ONE auditable bet per call (GameBetPlacementService::place): one idempotency key,
 * one reservation, one attribution row. A Place Bet slip holds several lines, so a slip is a loop over
 * that single placement. This class is that loop and nothing else; the two closures it is given are the
 * only places a bet is priced or bought, which is what makes the loop testable without a database and
 * what keeps every money decision in the code that already owns it.
 *
 * IT FOLLOWS THE SLIP RULES OF THE EXISTING BULK PURCHASE (App\Services\Betting\BulkBetService)
 *
 *  - PARTIAL SUCCESS IS FIRST-CLASS. A line refused by any gate is reported with its reason and the other
 *    lines go on. Lines that pass commit on their own, exactly as a single placement does; nothing here
 *    pretends a basket can be made atomic across independent reservations.
 *  - REPLAYS ARE PER LINE AND PER SLIP. Every line's idempotency key is derived deterministically from the
 *    slip's client key, the line's position and the line itself, so re-sending the same slip (a lost
 *    response, a double click, a retry) replays each line that was already bought and buys only those that
 *    were not. A key can never be shared by two different lines, which is what the lane's own
 *    `game_idempotency_key_reused` refusal would otherwise report as an error.
 *  - A REFUSAL IS A REPORTED OUTCOME, A FAULT IS NOT. LotteryGameException, BetDomainException (and so
 *    BetPurchaseException) and the real-money switch are business refusals and become line outcomes.
 *    Everything else (a database error, a provider fault) propagates untouched: its raw message must never
 *    enter a player-facing report, and the lines already bought stay bought and replay-safe.
 *
 * The report has the same keys as the bulk purchase report, plus `game_code` and a machine `reason_code`
 * on every refused line, so a client that already reads one report reads both.
 */
final class GameSlipRunner
{
    /**
     * @param  Closure(string, string, string, string, int, string): array<string, mixed>  $place  fn(gameCode, betType, number, stake, drawId, idempotencyKey): placement receipt
     * @param  Closure(string, string, string, string): array<string, mixed>  $quote  fn(gameCode, betType, number, stake): quote
     */
    public function __construct(
        private readonly Closure $place,
        private readonly Closure $quote,
        private readonly int $maxLines,
        private readonly string $currency,
    ) {}

    /**
     * Buy every line of a slip into one draw.
     *
     * @param  list<array{bet_type: string, number: string, stake: string}>  $lines
     * @return array{
     *     game_code: string,
     *     draw_id: int,
     *     requested: int,
     *     purchased: int,
     *     replayed: int,
     *     refused: int,
     *     total_charged: string,
     *     currency: string,
     *     items: list<array<string, mixed>>
     * }
     *
     * @throws BetPurchaseException an empty slip, or more lines than the slip cap
     */
    public function place(string $gameCode, int $drawId, array $lines, string $clientKey): array
    {
        $this->assertLineCount($lines);

        $items = [];
        $purchased = 0;
        $replayed = 0;
        $refused = 0;
        $totalCharged = '0.00';

        foreach (array_values($lines) as $index => $line) {
            $key = $this->itemKey($gameCode, $clientKey, $index, $line);

            $record = [
                'index' => $index,
                'outcome' => 'refused',
                'selection' => ['market' => $line['bet_type'], 'number' => $line['number']],
                'stake' => $line['stake'],
                'bet_id' => null,
                'bet_number' => null,
                'ticket_number' => null,
                'potential_payout' => null,
                'reason' => null,
                'reason_code' => null,
                'idempotency_key' => $key,
            ];

            try {
                $receipt = ($this->place)($gameCode, $line['bet_type'], $line['number'], $line['stake'], $drawId, $key);

                $isReplay = ($receipt['status'] ?? null) === 'replayed';

                $record['outcome'] = $isReplay ? 'replayed' : 'purchased';
                $record['selection']['number'] = (string) $receipt['number'];
                $record['stake'] = (string) $receipt['stake'];
                $record['bet_id'] = (int) $receipt['bet_id'];
                $record['potential_payout'] = (string) $receipt['potential_payout'];

                if ($isReplay) {
                    $replayed++;
                } else {
                    $purchased++;
                    $totalCharged = bcadd($totalCharged, (string) $receipt['stake'], 2);
                }
            } catch (LotteryGameException $e) {
                $refused++;
                $record['reason'] = $e->getMessage();
                $record['reason_code'] = $e->errorCode();
            } catch (BetDomainException $e) {
                $refused++;
                $record['reason'] = $e->getMessage();
                $record['reason_code'] = $e->errorCode() ?? 'bet_refused';
            } catch (FinancialException $e) {
                if ($e->errorCode() !== 'real_money_disabled') {
                    throw $e;
                }

                $refused++;
                $record['reason'] = 'Real-money operations are currently unavailable.';
                $record['reason_code'] = 'real_money_disabled';
            }

            $items[] = $record;
        }

        return [
            'game_code' => $gameCode,
            'draw_id' => $drawId,
            'requested' => count($lines),
            'purchased' => $purchased,
            'replayed' => $replayed,
            'refused' => $refused,
            'total_charged' => $totalCharged,
            'currency' => $this->currency,
            'items' => $items,
        ];
    }

    /**
     * Price every line of a slip without buying anything.
     *
     * A line the lane refuses to price (a number of the wrong width, an unknown bet type) is reported as an
     * unsellable line with the reason; it does not abort the other lines. The totals add up the sellable
     * lines only.
     *
     * @param  list<array{bet_type: string, number: string, stake: string}>  $lines
     * @return array{
     *     game_code: string,
     *     requested: int,
     *     sellable: int,
     *     refused: int,
     *     total_stake: string,
     *     total_potential_payout: string,
     *     currency: string,
     *     items: list<array<string, mixed>>
     * }
     *
     * @throws BetPurchaseException an empty slip, or more lines than the slip cap
     */
    public function quote(string $gameCode, array $lines): array
    {
        $this->assertLineCount($lines);

        $items = [];
        $sellable = 0;
        $totalStake = '0.00';
        $totalPayout = '0.00';

        foreach (array_values($lines) as $index => $line) {
            $item = [
                'index' => $index,
                'bet_type' => $line['bet_type'],
                'number' => $line['number'],
                'stake' => $line['stake'],
                'sellable' => false,
                'potential_payout' => null,
                'reason' => null,
                'reason_code' => null,
            ];

            try {
                $quote = ($this->quote)($gameCode, $line['bet_type'], $line['number'], $line['stake']);

                $item['number'] = (string) $quote['number'];
                $item['stake'] = (string) $quote['stake'];
                $item['sellable'] = $quote['sellable'] === true;
                $item['reason'] = (string) $quote['reason'];

                if ($item['sellable']) {
                    $item['potential_payout'] = (string) $quote['potential_payout'];
                    $sellable++;
                    $totalStake = bcadd($totalStake, $item['stake'], 2);
                    $totalPayout = bcadd($totalPayout, $item['potential_payout'], 2);
                } else {
                    $item['reason_code'] = (string) $quote['reason'];
                }
            } catch (LotteryGameException $e) {
                $item['reason'] = $e->getMessage();
                $item['reason_code'] = $e->errorCode();
            }

            $items[] = $item;
        }

        return [
            'game_code' => $gameCode,
            'requested' => count($lines),
            'sellable' => $sellable,
            'refused' => count($lines) - $sellable,
            'total_stake' => $totalStake,
            'total_potential_payout' => $totalPayout,
            'currency' => $this->currency,
            'items' => $items,
        ];
    }

    /**
     * @param  list<array{bet_type: string, number: string, stake: string}>  $lines
     */
    private function assertLineCount(array $lines): void
    {
        if ($lines === []) {
            throw BetPurchaseException::invariantViolated('game_slip_empty', ['submitted' => 0]);
        }

        if (count($lines) > $this->maxLines) {
            throw BetPurchaseException::invariantViolated('bulk_selection_cap', [
                'submitted' => count($lines),
                'cap' => $this->maxLines,
            ]);
        }
    }

    /**
     * Deterministic per-line key: slip key + position + the line itself, so a slip-level retry replays
     * exactly line for line. 64 characters matches the width of the purchase idempotency key.
     *
     * @param  array{bet_type: string, number: string, stake: string}  $line
     */
    private function itemKey(string $gameCode, string $clientKey, int $index, array $line): string
    {
        return substr(hash('sha256', implode('|', [
            'game-slip-item',
            $gameCode,
            $clientKey,
            (string) $index,
            $line['bet_type'],
            $line['number'],
            $line['stake'],
        ])), 0, 64);
    }
}
