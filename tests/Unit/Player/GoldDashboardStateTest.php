<?php

declare(strict_types=1);

namespace Tests\Unit\Player;

use App\Services\Player\GoldDashboardState;
use BackedEnum;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

enum FakeCurrency: string
{
    case THB = 'THB';
}

enum FakeBetStatus: string
{
    case Pending = 'pending';
    case Won = 'won';
    case Lost = 'lost';
    case Cancelled = 'cancelled';
}

enum FakeUserStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
}

enum FakeMarket: string
{
    case ThreeDirect = '3d_direct';
    case TwoTop = '2d_top';
}

/**
 * The adapter between what the dashboard controller passes to the view and the JSON the gold
 * dashboard draws. No framework, no database: plain objects stand in for the Eloquent models.
 */
final class GoldDashboardStateTest extends TestCase
{
    /**
     * @param array<string, string> $translations
     * @param array<string, mixed>  $config
     */
    private function builder(array $translations = [], array $config = [], array $routes = ['player.bet', 'player.draws', 'player.draws.detail']): GoldDashboardState
    {
        return new GoldDashboardState(
            translate: static function (string $key, array $replace = []) use ($translations): ?string {
                if (! isset($translations[$key])) {
                    return null;
                }
                $pairs = [];
                foreach ($replace as $name => $value) {
                    $pairs[':' . $name] = (string) $value;
                }

                return strtr($translations[$key], $pairs);
            },
            money: static fn (mixed $amount, mixed $currency): ?string => $amount === null || $amount === '' || ! $currency instanceof BackedEnum
                ? null
                : $currency->value . ' ' . number_format((float) $amount, 2),
            config: static fn (string $key): mixed => $config[$key] ?? null,
            route: static fn (string $name, array $params = []): ?string => in_array($name, $routes, true)
                ? '/' . $name . ($params === [] ? '' : '/' . implode('/', $params))
                : null,
            authUser: static fn (): mixed => null,
        );
    }

    private function draw(string $number, string $when, ?string $closes = null, int $id = 1, ?object $result = null): object
    {
        return (object) [
            'id' => $id,
            'draw_number' => $number,
            'scheduled_at' => new DateTimeImmutable($when),
            'betting_close_at' => $closes === null ? null : new DateTimeImmutable($closes),
            'result' => $result,
        ];
    }

    private function bet(string $ref, FakeBetStatus $status, array $items, string $stake = '50.00', string $payout = '25000.00'): object
    {
        $created = new class('2026-12-02 10:00:00+07:00') extends DateTimeImmutable {
            public function diffForHumans(): string
            {
                return '5 minutes ago';
            }
        };

        return (object) [
            'bet_number' => $ref,
            'status' => $status,
            'currency' => FakeCurrency::THB,
            'stake_amount' => $stake,
            'potential_payout' => $payout,
            'draw' => (object) ['draw_number' => '1234'],
            'items' => array_map(static fn (array $i): object => (object) $i, $items),
            'created_at' => $created,
        ];
    }

    /** @return array<string, mixed> */
    private function fullVars(): array
    {
        $result = (object) ['first_prize' => '123456', 'second_prize' => ['11111', '22222'], 'third_prize' => ['333', '444', '555']];

        return [
            'user' => (object) ['name' => 'Somchai Jaidee', 'username' => 'somchai', 'status' => FakeUserStatus::Active],
            'wallet' => (object) ['balance' => '12500.5', 'currency' => FakeCurrency::THB],
            'openDraw' => $this->draw('1234', '2026-12-16 15:00:00+07:00', '2026-12-16 14:00:00+07:00', 7),
            'upcomingDraw' => $this->draw('1235', '2026-12-31 15:00:00+07:00', null, 8),
            'latestCompletedDraw' => $this->draw('1233', '2026-12-01 15:00:00+07:00', null, 6, $result),
            'recentBets' => [
                $this->bet('T-1001', FakeBetStatus::Pending, [['number' => '123', 'market' => FakeMarket::ThreeDirect], ['number' => '45', 'market' => FakeMarket::TwoTop]]),
                $this->bet('T-0999', FakeBetStatus::Won, [['number' => '777', 'market' => FakeMarket::ThreeDirect]]),
            ],
        ];
    }

    public function test_full_state_has_every_block_the_page_draws(): void
    {
        $state = $this->builder([], ['lottery.markets.3d_direct.payout_multiplier' => 500, 'lottery.markets.2d_top.payout_multiplier' => '70'])
            ->build($this->fullVars());

        self::assertSame(2, $state['v']);
        self::assertSame('Somchai Jaidee', $state['user']['name']);
        self::assertSame('S', $state['user']['initials']);
        self::assertSame('somchai', $state['user']['username']);
        self::assertSame('active', $state['user']['status']);
        self::assertSame('ok', $state['user']['statusTone']);

        self::assertSame('12500.5', $state['stats']['balance']);
        self::assertSame('THB 12,500.50', $state['stats']['balanceText']);
        self::assertSame('THB', $state['stats']['currency']);

        self::assertSame('1234', $state['live']['drawNo']);
        self::assertSame('open', $state['live']['status']);
        self::assertSame('2026-12-16T15:00:00+07:00', $state['live']['drawAt']);
        self::assertSame('2026-12-16T14:00:00+07:00', $state['live']['closesAt']);
        self::assertSame('Thai', $state['live']['game']);
        self::assertSame('Lottery', $state['live']['name']);
        self::assertSame('/player.draws.detail/7', $state['live']['url']);

        self::assertCount(1, $state['results']);
        self::assertSame(['1', '2', '3', '4', '5', '6'], $state['results'][0]['balls']);
        self::assertSame('123456', $state['results'][0]['prizes']['first']);
        self::assertSame(['11111', '22222'], $state['results'][0]['prizes']['second']);
        self::assertSame(['333', '444', '555'], $state['results'][0]['prizes']['third']);
        // the next draw is the one that is open now, not the one after it
        self::assertSame('2026-12-16T15:00:00+07:00', $state['results'][0]['nextDrawAt']);

        self::assertCount(2, $state['upcoming']);
        self::assertSame(['green', 'blue'], array_column($state['upcoming'], 'tone'));

        self::assertCount(2, $state['activity']);
        self::assertSame(['bet', 'win'], array_column($state['activity'], 'type'));
        self::assertSame('Bet placed · 123, 45', $state['activity'][0]['text']);
        self::assertSame('T-1001', $state['activity'][0]['ref']);
        self::assertSame('5 minutes ago', $state['activity'][0]['ago']);

        self::assertCount(2, $state['bets']);
        self::assertSame('#1234', $state['bets'][0]['draw']);
        self::assertSame([['number' => '123', 'market' => '3d_direct'], ['number' => '45', 'market' => '2d_top']], $state['bets'][0]['items']);
        self::assertSame('THB 50.00', $state['bets'][0]['stake']);
        self::assertSame('THB 25,000.00', $state['bets'][0]['payout']);
        self::assertSame(['warn', 'ok'], array_column($state['bets'], 'tone'));

        self::assertSame('500', $state['payouts']['3d_direct']);
        self::assertSame('70', $state['payouts']['2d_top']);
        self::assertSame('Not configured', $state['payouts']['3d_tod']);

        self::assertNull($state['level']);
    }

    public function test_nothing_is_invented_when_the_data_is_missing(): void
    {
        $state = $this->builder()->build([]);

        self::assertNull($state['stats']['balance']);
        self::assertSame('Not configured', $state['stats']['balanceText']);
        self::assertNull($state['stats']['winnings']);
        self::assertNull($state['stats']['bets']);
        self::assertNull($state['stats']['points']);
        self::assertNull($state['stats']['balanceDelta']);
        self::assertNull($state['live']);
        self::assertSame([], $state['results']);
        self::assertSame([], $state['upcoming']);
        self::assertSame([], $state['activity']);
        self::assertSame([], $state['bets']);
        self::assertNull($state['level']);
        self::assertSame('', $state['user']['name']);
        self::assertSame('?', $state['user']['initials']);
        self::assertSame(0, $state['user']['notifications']);
    }

    public function test_a_scheduled_draw_is_shown_when_no_draw_is_open(): void
    {
        $vars = $this->fullVars();
        $vars['openDraw'] = null;

        $state = $this->builder()->build($vars);

        self::assertSame('1235', $state['live']['drawNo']);
        self::assertSame('scheduled', $state['live']['status']);
        self::assertCount(1, $state['upcoming']);
        self::assertSame('blue', $state['upcoming'][0]['tone']);
    }

    public function test_a_completed_draw_without_a_result_gives_no_result_card(): void
    {
        $vars = $this->fullVars();
        $vars['latestCompletedDraw'] = $this->draw('1233', '2026-12-01 15:00:00+07:00');

        self::assertSame([], $this->builder()->build($vars)['results']);
    }

    public function test_odd_data_never_throws_and_never_becomes_a_number(): void
    {
        $vars = $this->fullVars();
        $vars['recentBets'] = [
            'not a bet',
            ['bet_number' => 'A-1', 'status' => 'refunded', 'items' => 'oops', 'draw' => null],
            (object) ['id' => 9],
        ];
        $vars['latestCompletedDraw'] = $this->draw('1233', '2026-12-01 15:00:00+07:00', null, 6, (object) ['first_prize' => null, 'second_prize' => 'x', 'third_prize' => null]);
        $vars['wallet'] = (object) ['balance' => null, 'currency' => null];

        $state = $this->builder()->build($vars);

        self::assertCount(2, $state['bets']);
        self::assertSame('A-1', $state['bets'][0]['ref']);
        self::assertSame('REFUNDED', $state['bets'][0]['statusLabel']);
        self::assertSame('warn', $state['bets'][0]['tone']);
        self::assertSame('Not recorded', $state['bets'][0]['draw']);
        self::assertSame([], $state['bets'][0]['items']);
        self::assertSame('#9', $state['bets'][1]['ref']);
        self::assertSame('pending', $state['bets'][1]['status']);
        self::assertSame([], $state['results'][0]['balls']);
        self::assertNull($state['results'][0]['prizes']['first']);
        self::assertSame([], $state['results'][0]['prizes']['second']);
        self::assertNull($state['stats']['balance']);
        self::assertSame('Not configured', $state['stats']['balanceText']);
    }

    public function test_extras_carry_the_figures_only_the_application_can_compute(): void
    {
        $vars = $this->fullVars();
        $vars['dashboardExtras'] = [
            'stats' => ['winnings' => '1200', 'points' => 340, 'bets' => 15, 'balanceDelta' => 4.2],
            'level' => ['tier' => 'Gold', 'pct' => 64.6, 'next' => 'Platinum'],
            'notifications' => 3,
            'user' => ['avatar' => 'https://example.test/me.jpg'],
        ];

        $state = $this->builder()->build($vars);

        self::assertSame('1200', $state['stats']['winnings']);
        self::assertSame('THB 1,200.00', $state['stats']['winningsText']);
        self::assertSame(340, $state['stats']['points']);
        self::assertSame(15, $state['stats']['bets']);
        self::assertSame(4.2, $state['stats']['balanceDelta']);
        self::assertSame(['tier' => 'Gold', 'pct' => 65, 'next' => 'Platinum'], $state['level']);
        self::assertSame('Gold', $state['user']['tier']);
        self::assertSame(3, $state['user']['notifications']);
        self::assertSame('https://example.test/me.jpg', $state['user']['avatar']);
    }

    public function test_a_level_is_clamped_and_an_incomplete_level_is_dropped(): void
    {
        $over = $this->builder()->build(['dashboardExtras' => ['level' => ['tier' => 'Gold', 'pct' => 250]]]);
        $under = $this->builder()->build(['dashboardExtras' => ['level' => ['tier' => 'Gold', 'pct' => -5, 'next' => null]]]);
        $junk = $this->builder()->build(['dashboardExtras' => ['level' => ['tier' => 'Gold', 'pct' => 'abc']]]);
        $none = $this->builder()->build(['dashboardExtras' => ['level' => ['pct' => 50]]]);

        self::assertSame(100, $over['level']['pct']);
        self::assertSame(0, $under['level']['pct']);
        self::assertNull($under['level']['next']);
        self::assertSame(0, $junk['level']['pct']);
        self::assertNull($none['level']);
    }

    public function test_extras_may_replace_a_whole_block(): void
    {
        $state = $this->builder()->build(['dashboardExtras' => ['activity' => [['type' => 'deposit', 'text' => 'Deposit approved', 'ref' => '#D-1', 'ago' => '1h ago']]]]);

        self::assertSame('deposit', $state['activity'][0]['type']);
    }

    public function test_the_applications_own_words_win_then_the_gold_file_then_english(): void
    {
        $words = ['player.welcome_back' => 'Hello, :name!', 'gold_dashboard.start_playing' => 'Go!', 'player.status_active' => 'ACTIVE ACCOUNT'];
        $b = $this->builder($words);

        self::assertSame('Hello, Somchai!', $b->label('welcome_back', true, ['name' => 'Somchai']));
        self::assertSame('Go!', $b->label('start_playing'));
        self::assertSame('Go!', $b->label('start_playing', 'no_such_player_key'));
        self::assertSame('Your Trusted Lottery Platform', $b->label('hero_tagline'));
        self::assertSame('Welcome back, Somchai', $this->builder()->label('welcome_back', true, ['name' => 'Somchai']));
        self::assertSame('no_such_key', $b->label('no_such_key'));

        $state = $b->build($this->fullVars());
        self::assertSame('ACTIVE ACCOUNT', $state['user']['statusLabel']);
        self::assertSame('Hello, Somchai Jaidee!', $state['user']['welcome']);
    }

    public function test_a_suspended_account_is_marked_as_a_problem(): void
    {
        $state = $this->builder()->build(['user' => (object) ['name' => 'A', 'status' => FakeUserStatus::Suspended]]);

        self::assertSame('err', $state['user']['statusTone']);
        self::assertSame('Not configured', $state['user']['statusLabel']);
    }

    public function test_url_returns_the_first_route_that_exists_else_the_fallback(): void
    {
        $b = $this->builder();

        self::assertSame('/player.bet', $b->url('player.bet'));
        self::assertSame('/player.draws', $b->url(['nope.one', 'player.draws', 'player.bet']));
        self::assertSame('#', $b->url('nope'));
        self::assertSame('', $b->url('nope', [], ''));
    }

    public function test_the_browser_texts_keep_their_placeholders(): void
    {
        $t = $this->builder()->build([])['t'];

        self::assertSame(array_keys(GoldDashboardState::CLIENT), array_keys($t));
        self::assertStringContainsString(':no', $t['drawNo']);
        self::assertStringContainsString(':date', $t['nextDraw']);
        self::assertStringContainsString(':no', $t['drawHash']);
    }

    public function test_the_state_is_plain_json(): void
    {
        $state = $this->builder()->build($this->fullVars());
        $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        // Only strings, ints, null, lists and maps survive a JSON round trip unchanged: no object, enum or Carbon leaked.
        self::assertSame($state, json_decode($json, true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_the_english_table_and_the_three_lang_files_agree(): void
    {
        $root = dirname(__DIR__, 3);
        // The three files live in lang/ (Laravel 9+ default) or, in older projects, in resources/lang/.
        $load = static function (string $locale) use ($root): array {
            foreach (['/lang/', '/resources/lang/'] as $dir) {
                $file = $root . $dir . $locale . '/gold_dashboard.php';
                if (is_file($file)) {
                    return require $file;
                }
            }

            self::fail("lang/{$locale}/gold_dashboard.php is missing: copy the lang folder of the backend package into the project root (or resources/lang when the project keeps its translations there)");
        };
        $en = $load('en');
        $th = $load('th');
        $bn = $load('bn');

        self::assertSame(GoldDashboardState::EN, $en, 'GoldDashboardState::EN and lang/en/gold_dashboard.php must be identical');
        self::assertSame(array_keys($en), array_keys($th), 'lang/th is missing or has extra keys');
        self::assertSame(array_keys($en), array_keys($bn), 'lang/bn is missing or has extra keys');

        foreach ($en as $key => $english) {
            preg_match_all('/:[a-z]+/', $english, $expected);
            foreach (['th' => $th, 'bn' => $bn] as $locale => $table) {
                preg_match_all('/:[a-z]+/', $table[$key], $found);
                self::assertSame($expected[0], $found[0], "placeholder mismatch in {$locale}:{$key}");
                self::assertNotSame('', trim($table[$key]), "empty text in {$locale}:{$key}");
            }
        }

        foreach (GoldDashboardState::CLIENT as $name => $key) {
            self::assertArrayHasKey($key, $en, "CLIENT[{$name}] points at a missing text");
        }
    }
}
