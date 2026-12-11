<?php

declare(strict_types=1);

namespace App\Support\PlaceBet;

use App\Services\PlaceBet\Boards\LaoHanoi4DBoard;
use App\Services\PlaceBet\Boards\Pcso6DBoard;
use App\Services\PlaceBet\Boards\Speed88Board;
use Illuminate\Support\Facades\Route;

/**
 * The games that have their own Place Bet page, and where those pages live.
 *
 * Single source of truth for the tab strip on the page, the slug check in PlaceBetGameController, the
 * page title, the logo shown on the game card and in the slip, and the URL of every game page and
 * game-type page (2D, 3D, 3D Special, 4D ...).
 *
 * WHERE EACH GAME'S DRAWS COME FROM
 *  - GLO L6 is served by the existing `player.bet` controller (PlayerWebController::betSlip) and bought through
 *    the existing bulk purchase route.
 *  - Speed 88, Lao-Hanoi 4D and PCSO 6D map to a game code of the digit-game lane (`lottery_game`:
 *    speed_88, lao_hanoi_4d, pcso_6d). Their draws, rules and sellability are read from that lane
 *    (App\Services\LotteryGames) by the board provider named in `provider`, and their slips are bought
 *    through GameSlipPlacementService. A game the lane does not declare, or has not verified, is shown closed.
 *
 * Defaults can be overridden per game in config/place_bet.php (name, logo, display_markets, lottery_game,
 * provider). Unknown keys in the override are ignored.
 */
final class Games
{
    public const DEFAULT_SLUG = 'glo-l6';

    /**
     * @return array<string, array{
     *     slug: string,
     *     name: string,
     *     logo: string,
     *     display_markets: list<array{label: string, digits: int}>,
     *     lottery_game: string|null,
     *     provider: string|null
     * }>
     */
    public static function all(): array
    {
        // The game types of the design. Shown (inert) on a game's pages while no draw is open, so the
        // pages keep the same layout; an open draw brings its own real markets instead.
        $display = [
            ['label' => '2D', 'digits' => 2],
            ['label' => '3D', 'digits' => 3],
            ['label' => '3D Special', 'digits' => 3],
            ['label' => '4D', 'digits' => 4],
        ];

        $games = [
            'glo-l6' => ['name' => 'GLO L6', 'logo' => 'pb-glo.png', 'display_markets' => $display, 'lottery_game' => null, 'provider' => null],
            'speed-88' => ['name' => 'Speed 88', 'logo' => 'pb-logo-s88.png', 'display_markets' => $display, 'lottery_game' => 'speed_88', 'provider' => Speed88Board::class],
            'lao-hanoi-4d' => ['name' => 'Lao-Hanoi 4D', 'logo' => 'pb-logo-lao.png', 'display_markets' => $display, 'lottery_game' => 'lao_hanoi_4d', 'provider' => LaoHanoi4DBoard::class],
            'pcso-6d' => ['name' => 'PCSO 6D', 'logo' => 'pb-logo-pcso.png', 'display_markets' => $display, 'lottery_game' => 'pcso_6d', 'provider' => Pcso6DBoard::class],
        ];

        $overrides = config('place_bet.games', []);
        $overrides = is_array($overrides) ? $overrides : [];

        foreach ($games as $slug => $game) {
            $override = is_array($overrides[$slug] ?? null) ? $overrides[$slug] : [];
            $games[$slug] = ['slug' => $slug] + array_replace($game, array_intersect_key($override, $game));
        }

        return $games;
    }

    /**
     * The game for a slug; an empty or unknown slug gives the default game.
     *
     * @return array{slug: string, name: string, logo: string, display_markets: list<array{label: string, digits: int}>, lottery_game: string|null, provider: string|null}
     */
    public static function find(?string $slug): array
    {
        $games = self::all();

        return $games[$slug ?? ''] ?? $games[self::DEFAULT_SLUG];
    }

    /**
     * URL of a game's page, or of one of its game-type pages when $type is given. A null $type is the
     * game's own page, which shows its first game type.
     *
     *  - GLO L6 is served by the existing `player.bet` route (its controller supplies the draw), so its
     *    pages are `player.bet` and `player.bet?type=<type>`.
     *  - The other games use the clean routes of routes/place-bet-games.php when they are registered:
     *    /player/bet/{game} and /player/bet/{game}/{type}.
     *  - Without those routes every page is still reachable on `player.bet` as ?game=<game>&type=<type>.
     *
     * A missing `player.bet` route is a broken install and throws; it is never papered over with a dead link.
     */
    public static function url(string $slug, ?string $type = null): string
    {
        $query = $type === null ? [] : ['type' => $type];

        if ($slug === self::DEFAULT_SLUG) {
            return route('player.bet', $query);
        }

        if ($type === null && Route::has('player.bet.game')) {
            return route('player.bet.game', ['game' => $slug]);
        }

        if ($type !== null && Route::has('player.bet.game.type')) {
            return route('player.bet.game.type', ['game' => $slug, 'type' => $type]);
        }

        return route('player.bet', ['game' => $slug] + $query);
    }

    /**
     * The JSON endpoint the bet slip of a game posts to, or null when the game cannot be bought from here.
     *
     *  - GLO L6 posts to the existing bulk purchase route `player.bets.purchase`.
     *  - A digit-game lane game posts to `player.bet.game.purchase` (routes/place-bet-games.php). Without that
     *    route the page has nowhere to send a slip, so it reports null and the page is shown closed instead of
     *    pretending to take bets.
     */
    public static function purchaseUrl(string $slug): ?string
    {
        if ($slug === self::DEFAULT_SLUG) {
            return route('player.bets.purchase');
        }

        return Route::has('player.bet.game.purchase')
            ? route('player.bet.game.purchase', ['game' => $slug])
            : null;
    }
}
