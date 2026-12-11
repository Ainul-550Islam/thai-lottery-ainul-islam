<?php

declare(strict_types=1);

namespace App\Services\PlaceBet\Boards;

use App\Enums\BetStatus;
use App\Enums\BetType;
use App\Enums\Currency;
use App\Exceptions\LotteryGameException;
use App\Models\Bet;
use App\Models\Draw;
use App\Models\GameResultImport;
use App\Models\User;
use App\Services\LotteryGames\GameAvailabilityService;
use App\Services\LotteryGames\GameRegistry;
use App\Services\LotteryGames\GameResultIngestionService;
use App\Services\LotteryGames\UpcomingDrawsService;
use App\Services\PlaceBet\BettingWalletResolver;
use App\Services\PlaceBet\PlaceBetBoardProvider;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use LogicException;

/**
 * The Place Bet board of one digit game, read from the digit-game lane (App\Services\LotteryGames).
 *
 * EVERY VALUE COMES FROM THE SERVICE THAT OWNS IT
 *  - which game types exist, their width and multiplier: the game's own rule block (GameRegistry);
 *  - whether the game may be sold at all: GameAvailabilityService, the nine gates;
 *  - which draw a bet placed now would join, and when it closes: UpcomingDrawsService;
 *  - what was drawn: the lane's published results (GameResultIngestionService);
 *  - the wallet and currency: BettingWalletResolver, the same services the purchase charges through.
 * This class decides none of those; it only arranges the answers into the six values the page reads, plus
 * `closedReason`, `minStake` and `maxStake`.
 *
 * FAIL CLOSED, AND SAY WHY
 * A game is shown open only when the gates say it is sellable AND a draw is accepting bets AND the game has at
 * least one fully configured bet type. In every other case the page is closed and `closedReason` carries the
 * lane's own machine reason (`game_disabled`, `game_rules_unverified`, `game_no_open_draw` ...), which the page
 * turns into a sentence. Nothing is guessed to make a page look open: when the operator has not verified a
 * game's rules there is no draw to show and no market to offer.
 *
 * Concrete boards only name their game code.
 */
abstract class DigitGameBoard implements PlaceBetBoardProvider
{
    public function __construct(
        protected readonly GameRegistry $registry,
        protected readonly GameAvailabilityService $availability,
        protected readonly UpcomingDrawsService $upcoming,
        protected readonly GameResultIngestionService $results,
        protected readonly BettingWalletResolver $wallets,
    ) {}

    /**
     * The lane's code of this game (config/lottery_games.php), e.g. speed_88.
     */
    abstract protected function gameCode(): string;

    /**
     * @return array<string, mixed> the six board values plus closedReason, minStake and maxStake
     *
     * @throws LogicException when no signed-in player is on the request
     */
    public function board(Request $request): array
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new LogicException('A Place Bet board is only built for a signed-in player.');
        }

        $code = $this->gameCode();
        $purse = $this->wallets->forUser($user);

        $closed = [
            'bettingCurrency' => $purse['currency'],
            'wallet' => $purse['wallet'],
            'openDraw' => null,
            'marketOptions' => [],
            'lastResults' => $this->lastResults(),
            'liveFeed' => [],
            'closedReason' => null,
            'minStake' => null,
            'maxStake' => null,
        ];

        if (! $this->registry->declares($code)) {
            return ['closedReason' => $this->undeclaredReason()] + $closed;
        }

        $definition = $this->registry->definition($code);

        $closed['marketOptions'] = DigitGameMarkets::options($definition);
        $closed['minStake'] = $definition->minStake;
        $closed['maxStake'] = $definition->maxStake;

        $capability = $this->availability->capability($code);

        if (! $capability->isSellable()) {
            return ['closedReason' => $capability->reason] + $closed;
        }

        if ($closed['marketOptions'] === []) {
            return ['closedReason' => 'game_not_configured'] + $closed;
        }

        try {
            $draw = $this->upcoming->drawForPlacement($code);
        } catch (LotteryGameException $e) {
            // The gates said sellable a moment ago and the draw has closed since: a normal, momentary state that
            // the page shows as "no draw is open". Any other refusal is not that and is not hidden.
            if ($e->errorCode() !== 'game_not_sellable') {
                throw $e;
            }

            return ['closedReason' => 'game_no_open_draw'] + $closed;
        }

        return ['openDraw' => $draw, 'liveFeed' => $this->liveFeed($draw)] + $closed;
    }

    /**
     * The reason shown when the lane does not declare this game at all.
     */
    protected function undeclaredReason(): string
    {
        return 'game_unknown';
    }

    /**
     * The "Last draw results" panel: the lane's published results, newest first. A result that is only staged is
     * an unconfirmed claim and is never shown.
     *
     * @return list<array{draw_number: string, first_prize: string|null, bottom_two: string|null, has_bottom_two: bool, published_at: string|null}>
     */
    protected function lastResults(): array
    {
        $rows = [];

        foreach ($this->results->recent($this->gameCode(), 25) as $row) {
            $digits = $row['digits'] ?? null;

            if (($row['status'] ?? null) !== GameResultImport::STATUS_PUBLISHED || ! is_string($digits) || $digits === '') {
                continue;
            }

            $publishedAt = $row['published_at'] ?? null;

            $rows[] = [
                'draw_number' => (string) $row['draw_no'],
                'first_prize' => $digits,
                // A digit game publishes one number: there is no second prize, so the page leaves that row out.
                'bottom_two' => null,
                'has_bottom_two' => false,
                'published_at' => is_string($publishedAt) ? CarbonImmutable::parse($publishedAt)->format('d M Y') : null,
            ];

            if (count($rows) === 5) {
                break;
            }
        }

        return $rows;
    }

    /**
     * The newest bets of the open draw, as the page shows them: players are one-way anonymous codes, never a
     * name, e-mail or id (the same mapping as the GLO L6 page).
     *
     * @return list<array{player: string, type: string, stake: string, when: string|null}>
     */
    private function liveFeed(Draw $draw): array
    {
        return Bet::query()
            ->where('draw_id', $draw->getKey())
            ->whereNotIn('status', [BetStatus::Cancelled->value, BetStatus::Refunded->value])
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(static fn (Bet $bet): array => [
                'player' => 'P-'.strtoupper(substr(hash('sha256', $bet->user_id.'|'.config('app.key')), 0, 5)),
                'type' => $bet->type instanceof BetType ? strtoupper($bet->type->value) : '',
                'stake' => $bet->currency instanceof Currency ? $bet->currency->format((string) $bet->stake_amount) : '',
                'when' => $bet->created_at?->diffForHumans(),
            ])
            ->all();
    }
}
