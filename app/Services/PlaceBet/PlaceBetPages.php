<?php

declare(strict_types=1);

namespace App\Services\PlaceBet;

use App\Support\PlaceBet\Games;
use App\Support\PlaceBet\GameTypes;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use UnexpectedValueException;

/**
 * Works out what a Place Bet page shows: which game, which game type, and the draw data behind them.
 *
 * Where a game's draw data comes from:
 *  1. its PlaceBetBoardProvider (Games::all(), config place_bet.games.<slug>.provider), the only code that knows how
 *     that game's draws, markets, results and wallet are read. Speed 88, Lao-Hanoi 4D and PCSO 6D read them from the
 *     digit-game lane; GLO L6 is read by the existing player.bet controller;
 *  2. nothing: a game without a provider is shown closed, with the same design and inert controls;
 *  3. the local preview (config place_bet.preview.enabled), which only ever stands in for a game that is CLOSED: it
 *     adds a sample draw so the page can be clicked through before the game is open. It can never be switched on
 *     in production and it can never place a bet.
 *
 * A page never shows another game's draw under this game's name, and a page with nowhere to send its slip is never
 * shown open.
 */
final class PlaceBetPages
{
    /** Keys a board must carry; the page reads each of them. */
    private const BOARD_KEYS = ['bettingCurrency', 'wallet', 'openDraw', 'marketOptions', 'lastResults', 'liveFeed'];

    /**
     * The draw data for one game: the six board keys, `preview` (true only for the local sample draw) and
     * whatever extras the provider adds (`closedReason`, `minStake`, `maxStake`).
     *
     * @param  array{slug: string, name: string, display_markets: list<array{label: string, digits: int}>, provider: string|null}  $game
     * @return array<string, mixed>
     */
    public function board(array $game, Request $request): array
    {
        $board = $game['provider'] !== null
            ? $this->providerBoard($game, $request) + ['preview' => false]
            : $this->closedBoard();

        // The local preview only ever stands in for a game that is closed; an open game is never replaced.
        if ($board['openDraw'] === null && (bool) config('place_bet.preview.enabled', false)) {
            return $this->previewBoard($game, $board);
        }

        return $board;
    }

    /**
     * Everything the page needs to know about itself.
     *
     * $gameSlug and $typeSlug are the route's own values; without them (the existing `player.bet` route) the page
     * reads ?game= and ?type= from the query string, and no game means GLO L6, no type means the game's first type.
     * $board is the draw data the caller already has for that game: the existing controller's data for GLO L6,
     * or board() for any other game. When the existing `player.bet` route is asked for another game by ?game=,
     * that game's own board replaces the GLO L6 data it was handed.
     *
     * Unknown games and unknown game types are a 404, never a silent fall-back to another page.
     *
     * @param  array<string, mixed>  $board
     * @return array{
     *     slug: string,
     *     game: array{slug: string, name: string, logo: string, display_markets: list<array{label: string, digits: int}>, provider: string|null},
     *     games: array<string, array{slug: string, name: string, logo: string, display_markets: list<array{label: string, digits: int}>, provider: string|null}>,
     *     board: array<string, mixed>,
     *     preview: bool,
     *     purchase_url: string|null,
     *     types: non-empty-list<array{slug: string, market: string|null, label: string, digits: int}>,
     *     type: array{slug: string, market: string|null, label: string, digits: int}
     * }
     */
    public function resolve(?string $gameSlug, ?string $typeSlug, array $board, Request $request): array
    {
        $games = Games::all();
        $slug = $gameSlug ?? $this->queryString($request, 'game') ?? Games::DEFAULT_SLUG;

        if (! array_key_exists($slug, $games)) {
            throw new NotFoundHttpException(sprintf('There is no Place Bet page for the game "%s".', $slug));
        }

        $game = $games[$slug];

        // The existing player.bet controller only knows the GLO L6 draw.
        if ($gameSlug === null && $slug !== Games::DEFAULT_SLUG) {
            $board = $this->board($game, $request);
        }

        foreach (self::BOARD_KEYS as $key) {
            if (! array_key_exists($key, $board)) {
                throw new UnexpectedValueException(sprintf('The board for "%s" did not carry the "%s" key.', $slug, $key));
            }
        }

        // A page with nowhere to send its slip must not look open: without the purchase route the game is closed.
        $purchaseUrl = Games::purchaseUrl($slug);

        if ($purchaseUrl === null && $board['openDraw'] !== null && ! (bool) ($board['preview'] ?? false)) {
            $board['openDraw'] = null;
            $board['closedReason'] = 'purchase_unavailable';
        }

        $types = GameTypes::list((array) $board['marketOptions'], $game['display_markets']);
        $requestedType = $typeSlug ?? $this->queryString($request, 'type');
        $type = GameTypes::find($types, $requestedType);

        if ($type === null) {
            throw new NotFoundHttpException(sprintf('%s has no game type "%s".', $game['name'], (string) $requestedType));
        }

        return [
            'slug' => $slug,
            'game' => $game,
            'games' => $games,
            'board' => $board,
            'preview' => (bool) ($board['preview'] ?? false),
            'purchase_url' => $purchaseUrl,
            'types' => $types,
            'type' => $type,
        ];
    }

    /**
     * A query-string value, null when it is absent or empty. An array there (?game[]=x) can never name a page.
     */
    private function queryString(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw new NotFoundHttpException(sprintf('The "%s" query value must be text.', $key));
        }

        return $value;
    }

    /**
     * @param  array{slug: string, provider: string|null}  $game
     * @return array<string, mixed>
     */
    private function providerBoard(array $game, Request $request): array
    {
        $provider = $game['provider'];

        if ($provider === null || ! is_a($provider, PlaceBetBoardProvider::class, true)) {
            throw new UnexpectedValueException(sprintf(
                'place_bet.games.%s.provider must implement %s, %s given.',
                $game['slug'],
                PlaceBetBoardProvider::class,
                (string) $provider,
            ));
        }

        $board = app()->make($provider)->board($request);

        foreach (self::BOARD_KEYS as $key) {
            if (! array_key_exists($key, $board)) {
                throw new UnexpectedValueException(sprintf('%s::board() did not return the "%s" key.', $provider, $key));
            }
        }

        foreach ((array) $board['marketOptions'] as $market => $option) {
            if (! is_array($option) || ! isset($option['label'], $option['digits'], $option['multiplier'])) {
                throw new UnexpectedValueException(sprintf(
                    '%s::board() market "%s" needs label, digits and multiplier.',
                    $provider,
                    (string) $market,
                ));
            }
        }

        return $board;
    }

    /**
     * A local sample draw for a CLOSED game, so every control of the page (number grid, Quick Pick, bet amount, bet
     * slip) can be tried before the game is open. The game's real wallet, results and game types are kept when the
     * board has them; otherwise the design's display markets are used.
     *
     * It has no draw id, so the slip can be filled but Confirm Bet stays off and nothing is ever sent to a purchase
     * route. It refuses to exist in production.
     *
     * @param  array{slug: string, display_markets: list<array{label: string, digits: int}>}  $game
     * @param  array<string, mixed>  $closed  the closed board it stands in for
     * @return array<string, mixed>
     */
    private function previewBoard(array $game, array $closed): array
    {
        if (app()->environment('production')) {
            throw new RuntimeException('place_bet.preview.enabled (PLACE_BET_PREVIEW) must never be on in production: the preview shows a sample draw that no real player can bet on.');
        }

        $marketOptions = (array) $closed['marketOptions'];

        if ($marketOptions === []) {
            foreach (GameTypes::list([], $game['display_markets']) as $type) {
                $marketOptions[$type['slug']] = [
                    'label' => $type['label'],
                    'digits' => $type['digits'],
                    // Placeholder so the slip can total a line; the preview shows no real odds.
                    'multiplier' => 1,
                ];
            }
        }

        return [
            'openDraw' => (object) [
                'id' => null,
                'draw_number' => 'PREVIEW',
                'betting_close_at' => Carbon::now()->addMinutes(7)->addSeconds(42),
            ],
            'marketOptions' => $marketOptions,
            'closedReason' => null,
            'preview' => true,
        ] + $closed;
    }

    /**
     * @return array<string, mixed>
     */
    private function closedBoard(): array
    {
        return [
            'bettingCurrency' => null,
            'wallet' => null,
            'openDraw' => null,
            'marketOptions' => [],
            'lastResults' => [],
            'liveFeed' => [],
            'preview' => false,
        ];
    }
}
