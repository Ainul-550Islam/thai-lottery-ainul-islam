<?php

declare(strict_types=1);

namespace Tests\Feature\PlaceBet;

use App\Services\PlaceBet\Boards\LaoHanoi4DBoard;
use App\Services\PlaceBet\Boards\Pcso6DBoard;
use App\Services\PlaceBet\Boards\Speed88Board;
use App\Services\PlaceBet\PlaceBetBoardProvider;
use App\Services\PlaceBet\PlaceBetPages;
use App\Support\PlaceBet\Games;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;
use UnexpectedValueException;

final class PlaceBetPagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The lane games ship with their real board providers, which read the digit-game lane's database. These
        // tests are about how a page is resolved, so every game starts without a provider unless a test sets one.
        foreach (['speed-88', 'lao-hanoi-4d', 'pcso-6d'] as $slug) {
            config(['place_bet.games.'.$slug.'.provider' => null]);
        }
    }

    public function test_the_lane_games_map_to_their_lane_codes_and_their_board_providers(): void
    {
        config(['place_bet.games' => []]);

        $games = Games::all();

        $this->assertNull($games['glo-l6']['lottery_game']);
        $this->assertNull($games['glo-l6']['provider']);
        $this->assertSame('speed_88', $games['speed-88']['lottery_game']);
        $this->assertSame(Speed88Board::class, $games['speed-88']['provider']);
        $this->assertSame('lao_hanoi_4d', $games['lao-hanoi-4d']['lottery_game']);
        $this->assertSame(LaoHanoi4DBoard::class, $games['lao-hanoi-4d']['provider']);
        $this->assertSame('pcso_6d', $games['pcso-6d']['lottery_game']);
        $this->assertSame(Pcso6DBoard::class, $games['pcso-6d']['provider']);
    }

    public function test_every_game_offers_the_game_types_of_the_design(): void
    {
        $games = Games::all();

        $this->assertSame(['glo-l6', 'speed-88', 'lao-hanoi-4d', 'pcso-6d'], array_keys($games));

        foreach ($games as $game) {
            $this->assertSame(['2D', '3D', '3D Special', '4D'], array_column($game['display_markets'], 'label'));
        }
    }

    public function test_a_game_without_a_board_is_a_closed_page_on_its_first_game_type(): void
    {
        $page = $this->pageOf('speed-88', null);

        $this->assertSame('speed-88', $page['slug']);
        $this->assertSame('2d', $page['type']['slug']);
        $this->assertSame(['2d', '3d', '3d-special', '4d'], array_column($page['types'], 'slug'));
        $this->assertNull($page['board']['openDraw']);
        $this->assertFalse($page['preview']);
    }

    public function test_every_game_type_of_a_game_is_its_own_page(): void
    {
        foreach (['2d' => 2, '3d' => 3, '3d-special' => 3, '4d' => 4] as $slug => $digits) {
            $page = $this->pageOf('lao-hanoi-4d', $slug);

            $this->assertSame($slug, $page['type']['slug']);
            $this->assertSame($digits, $page['type']['digits']);
        }
    }

    public function test_an_unknown_game_is_a_404(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->pageOf('lotto-99', null);
    }

    public function test_an_unknown_game_type_is_a_404(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->pageOf('pcso-6d', '5d');
    }

    public function test_the_existing_player_bet_route_reads_game_and_type_from_the_query_string(): void
    {
        $page = $this->resolve(null, null, $this->gloBoard(), '/player/bet?game=pcso-6d&type=4d');

        $this->assertSame('pcso-6d', $page['slug']);
        $this->assertSame('4d', $page['type']['slug']);
        // Never the GLO L6 draw under another game's name.
        $this->assertNull($page['board']['openDraw']);
        $this->assertSame([], $page['board']['marketOptions']);
    }

    public function test_an_unknown_game_in_the_query_string_is_a_404(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->resolve(null, null, $this->gloBoard(), '/player/bet?game=lotto-99');
    }

    public function test_an_array_in_the_query_string_is_a_404(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->resolve(null, null, $this->gloBoard(), '/player/bet?type[]=3d');
    }

    public function test_glo_l6_keeps_the_controllers_draw_and_takes_its_game_types_from_the_market_keys(): void
    {
        $page = $this->resolve(null, null, $this->gloBoard(), '/player/bet?type=three-digit');

        $this->assertSame('glo-l6', $page['slug']);
        $this->assertSame('three-digit', $page['type']['slug']);
        $this->assertSame('three_digit', $page['type']['market']);
        $this->assertSame(['two-digit', 'three-digit'], array_column($page['types'], 'slug'));
        $this->assertSame(128765, $page['board']['openDraw']->id);
    }

    public function test_the_preview_gives_a_game_a_sample_draw_that_cannot_be_bet_on(): void
    {
        config(['place_bet.preview.enabled' => true]);

        $page = $this->pageOf('speed-88', '3d-special');

        $this->assertTrue($page['preview']);
        $this->assertSame('3d-special', $page['type']['slug']);
        $this->assertSame(['2d', '3d', '3d-special', '4d'], array_keys($page['board']['marketOptions']));
        $this->assertNull($page['board']['openDraw']->id);
        $this->assertSame('PREVIEW', $page['board']['openDraw']->draw_number);
        $this->assertNotNull($page['board']['openDraw']->betting_close_at);
    }

    public function test_the_preview_stands_in_only_for_a_closed_game_and_never_replaces_an_open_one(): void
    {
        config(['place_bet.preview.enabled' => true]);

        config(['place_bet.games.speed-88.provider' => ClosedSpeed88Provider::class]);
        $closed = $this->pageOf('speed-88', null);

        $this->assertTrue($closed['preview']);
        $this->assertNull($closed['board']['openDraw']->id);
        $this->assertSame(['exact_4d'], array_keys($closed['board']['marketOptions']), 'the preview keeps the real game types of the board it stands in for');

        config(['place_bet.games.speed-88.provider' => ValidSpeed88Provider::class]);
        $open = $this->pageOf('speed-88', null);

        $this->assertFalse($open['preview']);
        $this->assertSame('S88-1', $open['board']['openDraw']->draw_number);
    }

    public function test_a_closed_board_keeps_the_reason_and_the_stake_bounds_its_provider_gave(): void
    {
        config(['place_bet.games.speed-88.provider' => ClosedSpeed88Provider::class]);

        $page = $this->pageOf('speed-88', null);

        $this->assertFalse($page['preview']);
        $this->assertNull($page['board']['openDraw']);
        $this->assertSame('game_rules_unverified', $page['board']['closedReason']);
        $this->assertSame('10', $page['board']['minStake']);
        $this->assertSame('1000', $page['board']['maxStake']);
        $this->assertSame('exact-4d', $page['type']['slug'], 'a configured game shows its own game types, not the design defaults');
    }

    public function test_the_preview_can_never_be_on_in_production(): void
    {
        config(['place_bet.preview.enabled' => true]);
        $this->app->detectEnvironment(static fn (): string => 'production');

        $this->expectException(RuntimeException::class);

        $this->pageOf('speed-88', null);
    }

    public function test_a_provider_supplies_the_board_of_its_game(): void
    {
        config(['place_bet.games.speed-88.provider' => ValidSpeed88Provider::class]);

        $page = $this->pageOf('speed-88', 'four-digit');

        $this->assertFalse($page['preview']);
        $this->assertSame('four-digit', $page['type']['slug']);
        $this->assertSame('S88-1', $page['board']['openDraw']->draw_number);
    }

    public function test_a_provider_with_an_incomplete_board_is_a_loud_error(): void
    {
        config(['place_bet.games.speed-88.provider' => IncompleteSpeed88Provider::class]);

        $this->expectException(UnexpectedValueException::class);

        $this->pageOf('speed-88', null);
    }

    public function test_a_provider_that_is_not_a_board_provider_is_a_loud_error(): void
    {
        config(['place_bet.games.speed-88.provider' => self::class]);

        $this->expectException(UnexpectedValueException::class);

        $this->pageOf('speed-88', null);
    }

    /**
     * The page of a game other than GLO L6, as PlaceBetGameController resolves it.
     *
     * @return array<string, mixed>
     */
    private function pageOf(string $game, ?string $type): array
    {
        $request = Request::create('/player/bet/'.$game.($type === null ? '' : '/'.$type));
        $pages = $this->app->make(PlaceBetPages::class);
        $board = $pages->board(Games::all()[$game] ?? ['slug' => $game, 'name' => $game, 'display_markets' => [], 'provider' => null], $request);

        return $pages->resolve($game, $type, $board, $request);
    }

    /**
     * @param  array<string, mixed>  $board
     * @return array<string, mixed>
     */
    private function resolve(?string $game, ?string $type, array $board, string $url): array
    {
        return $this->app->make(PlaceBetPages::class)->resolve($game, $type, $board, Request::create($url));
    }

    /**
     * What the existing player.bet controller hands the page: GLO L6 with an open draw.
     *
     * @return array<string, mixed>
     */
    private function gloBoard(): array
    {
        return [
            'bettingCurrency' => null,
            'wallet' => null,
            'openDraw' => (object) ['id' => 128765, 'draw_number' => '128765', 'betting_close_at' => null],
            'marketOptions' => [
                'two_digit' => ['label' => '2D', 'digits' => 2, 'multiplier' => 90],
                'three_digit' => ['label' => '3D', 'digits' => 3, 'multiplier' => 800],
            ],
            'lastResults' => [],
            'liveFeed' => [],
        ];
    }
}

final class ValidSpeed88Provider implements PlaceBetBoardProvider
{
    public function board(Request $request): array
    {
        return [
            'bettingCurrency' => null,
            'wallet' => null,
            'openDraw' => (object) ['id' => 1, 'draw_number' => 'S88-1', 'betting_close_at' => null],
            'marketOptions' => [
                'two_digit' => ['label' => '2D', 'digits' => 2, 'multiplier' => 90],
                'four_digit' => ['label' => '4D', 'digits' => 4, 'multiplier' => 5000],
            ],
            'lastResults' => [],
            'liveFeed' => [],
        ];
    }
}

final class IncompleteSpeed88Provider implements PlaceBetBoardProvider
{
    public function board(Request $request): array
    {
        return [
            'bettingCurrency' => null,
            'wallet' => null,
            'openDraw' => (object) ['id' => 1, 'draw_number' => 'S88-1', 'betting_close_at' => null],
            'marketOptions' => ['two_digit' => ['label' => '2D', 'digits' => 2]],
            'lastResults' => [],
            'liveFeed' => [],
        ];
    }
}

final class ClosedSpeed88Provider implements PlaceBetBoardProvider
{
    public function board(Request $request): array
    {
        return [
            'bettingCurrency' => null,
            'wallet' => null,
            'openDraw' => null,
            'marketOptions' => ['exact_4d' => ['label' => '4D', 'digits' => 4, 'multiplier' => '5000']],
            'lastResults' => [],
            'liveFeed' => [],
            'closedReason' => 'game_rules_unverified',
            'minStake' => '10',
            'maxStake' => '1000',
        ];
    }
}
