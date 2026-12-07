<?php

declare(strict_types=1);

namespace App\Services\Player;

use BackedEnum;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Stringable;
use Throwable;
use Traversable;

/**
 * Turns what the player dashboard controller already hands to the view (user, wallet, openDraw,
 * upcomingDraw, latestCompletedDraw, recentBets) into the state JSON the gold dashboard draws
 * (resources/js/gold-dashboard.js, DashboardState). The controller does not change.
 *
 * Rules this class keeps:
 *   - Nothing is invented. A number the application does not supply is null; the page shows "—".
 *   - Nothing here throws on odd data: a missing relation, a null draw or an unexpected enum yields null.
 *   - Money is formatted by the application's own Money class (the same one the old dashboard used).
 *   - Dates leave as ISO 8601 with an offset; the browser draws them in Asia/Bangkok.
 *
 * Optional extra data, for figures only the application can compute, goes in one array the controller
 * may pass to the view as $dashboardExtras:
 *
 *   'dashboardExtras' => [
 *       'stats'         => ['winnings' => '1200.00', 'points' => 340, 'bets' => 15, 'balanceDelta' => 4.2],
 *       'level'         => ['tier' => 'Gold', 'pct' => 65, 'next' => 'Platinum'],
 *       'notifications' => 3,
 *       'user'          => ['avatar' => 'https://…/me.jpg', 'tier' => 'Gold Member'],
 *   ]
 *
 * Any of 'live', 'results', 'upcoming', 'activity', 'bets' or 'payouts' in that array replaces the
 * block built here, for applications that have richer data.
 */
final class GoldDashboardState
{
    public const VERSION = 2;

    /**
     * English fallback for every text. lang/en/gold_dashboard.php holds the same table; a test keeps the
     * two identical. It lets the page read correctly even if the lang files were not copied.
     *
     * @var array<string, string>
     */
    public const EN = [
        'page_title' => 'Dashboard',
        'page_lead' => 'Your account, wallet and draws at a glance.',
        'js_required' => 'Please turn on JavaScript to see your dashboard.',
        'load_error' => 'Could not load dashboard data. Refresh the page.',
        'summary' => 'Account summary',
        'game_default' => 'Thai Lottery',
        'hero_tagline' => 'Your Trusted Lottery Platform',
        'hero_sub' => 'Play • Win • Enjoy',
        'start_playing' => 'Start Playing',
        'stat_balance' => 'Total Balance',
        'stat_winnings' => 'Total Winnings',
        'stat_bets' => 'Total Bets',
        'stat_points' => 'Reward Points',
        'live_draws' => 'Live Draws',
        'draw_no' => 'Draw No.',
        'js_draw_no' => 'Draw No. :no',
        'view_details' => 'View Details',
        'view_all' => 'View All →',
        'hrs' => 'Hrs',
        'min' => 'Min',
        'sec' => 'Sec',
        'latest_results' => 'Latest Results',
        'next_draw' => 'Next Draw: :date',
        'not_published' => 'Not published',
        'not_recorded' => 'Not recorded',
        'not_scheduled' => 'Not scheduled',
        'not_configured' => 'Not configured',
        'upcoming_draws' => 'Upcoming Draws',
        'no_upcoming' => 'No upcoming draws',
        'quick_actions' => 'Quick Actions',
        'qa_bet' => 'Place Bet',
        'qa_deposit' => 'Deposit',
        'qa_convert' => 'Convert',
        'qa_withdraw' => 'Withdraw',
        'qa_history' => 'History',
        'recent_activity' => 'Your Recent Activity',
        'no_activity' => 'No recent activity',
        'activity_bet_placed' => 'Bet placed',
        'activity_bet_won' => 'Bet won',
        'activity_bet_lost' => 'Bet lost',
        'activity_bet_cancelled' => 'Bet cancelled',
        'player_level' => 'Player Level',
        'next_level' => 'Next Level:',
        'level_unavailable' => 'Your grade is not available yet.',
        'view_grade' => 'View my grade',
        'need_help' => 'Need Help?',
        'help_text' => 'Our 24/7 Support Team is always here for you!',
        'contact_us' => 'Contact Us',
        'account' => 'My Account',
        'welcome_back' => 'Welcome back, :name',
        'account_subtitle' => 'Here is your account at a glance.',
        'username_label' => 'Username',
        'status_label' => 'Status',
        'next_official_draw' => 'Next Official Draw',
        'draw_hash' => 'Draw #:no',
        'betting_closes_in' => 'Betting closes in',
        'draw_starts_in' => 'Draw starts in',
        'draw_date_label' => 'Draw date',
        'countdown_closed' => 'Betting closed',
        'enter_bet_slip' => 'Enter bet slip',
        'payout_rates' => 'Payout Rates',
        'payout_rate_3d_top' => '3D Top payout rate',
        'payout_rate_2d' => '2D payout rate',
        'payout_rate_3d_tod' => '3D Tod payout rate',
        'latest_official_results' => 'Latest Official Results',
        'first_prize' => 'First prize (6 digits)',
        'second_prize' => 'Second prize',
        'third_prize' => 'Third prize',
        'my_recent_wagers' => 'My Recent Wagers',
        'recent_wagers_lead' => 'Your latest tickets and their status.',
        'view_all_wagers' => 'View all wagers',
        'col_ticket_ref' => 'Ticket ref',
        'col_draw' => 'Draw',
        'col_items_numbers' => 'Numbers',
        'col_stake' => 'Stake',
        'col_potential_payout' => 'Potential payout',
        'col_status' => 'Status',
        'no_recent_wagers' => 'No recent wagers.',
        'place_first_bet' => 'Place your first bet',
        'status_open' => 'Open',
        'status_scheduled' => 'Scheduled',
        'status_won' => 'Won',
        'status_lost' => 'Lost',
        'status_cancelled' => 'Cancelled',
        'status_pending' => 'Pending',
    ];

    /**
     * Texts the browser builds itself (state.t). Key = name used by gold-dashboard.js, value = key above.
     *
     * @var array<string, string>
     */
    public const CLIENT = [
        'drawNo' => 'js_draw_no',
        'nextDraw' => 'next_draw',
        'notPublished' => 'not_published',
        'notRecorded' => 'not_recorded',
        'notScheduled' => 'not_scheduled',
        'noActivity' => 'no_activity',
        'noUpcoming' => 'no_upcoming',
        'noWagers' => 'no_recent_wagers',
        'placeFirstBet' => 'place_first_bet',
        'closesIn' => 'betting_closes_in',
        'startsIn' => 'draw_starts_in',
        'closed' => 'countdown_closed',
        'drawHash' => 'draw_hash',
    ];

    /**
     * @param Closure(string, array<string, mixed>): ?string $translate  null when the key does not exist
     * @param Closure(mixed, mixed): ?string                 $money      formatted amount, null when it cannot be formatted
     * @param Closure(string): mixed                         $config
     * @param Closure(string, array<int|string, mixed>): ?string $route  null when the route does not exist
     * @param Closure(): mixed                               $authUser
     */
    public function __construct(
        private readonly Closure $translate,
        private readonly Closure $money,
        private readonly Closure $config,
        private readonly Closure $route,
        private readonly Closure $authUser,
    ) {
    }

    /** The builder wired to the running application. */
    public static function make(): self
    {
        return new self(
            translate: static function (string $key, array $replace = []): ?string {
                try {
                    $translator = app('translator');

                    return $translator->has($key) ? (string) $translator->get($key, $replace) : null;
                } catch (Throwable) {
                    return null;
                }
            },
            money: static function (mixed $amount, mixed $currency): ?string {
                if ($amount === null || $amount === '' || ! $currency instanceof \App\Enums\Currency) {
                    return null;
                }

                try {
                    return \App\Services\Finance\Money::of((string) $amount, $currency)->format();
                } catch (Throwable) {
                    return null;
                }
            },
            config: static fn (string $key): mixed => config($key),
            route: static function (string $name, array $params = []): ?string {
                try {
                    return \Illuminate\Support\Facades\Route::has($name) ? route($name, $params) : null;
                } catch (Throwable) {
                    return null;
                }
            },
            authUser: static fn (): mixed => auth()->user(),
        );
    }

    // ------------------------------------------------------------------------------------------------
    // Text and links for the Blade view
    // ------------------------------------------------------------------------------------------------

    /**
     * A page text. Order: the application's own player.<key> text (pass true, or its other name) so the
     * words the old dashboard used stay; then gold_dashboard.<key>; then the English table above.
     *
     * @param array<string, mixed> $replace
     */
    public function label(string $key, bool|string $player = false, array $replace = []): string
    {
        if ($player !== false) {
            $hit = ($this->translate)('player.' . ($player === true ? $key : $player), $replace);
            if (is_string($hit) && $hit !== '') {
                return $hit;
            }
        }

        $hit = ($this->translate)('gold_dashboard.' . $key, $replace);
        if (is_string($hit) && $hit !== '') {
            return $hit;
        }

        return self::fill(self::EN[$key] ?? $key, $replace);
    }

    /**
     * First route in $names that exists, else $fallback. Never throws.
     *
     * @param array<int, string>|string $names
     * @param array<int|string, mixed>  $params
     */
    public function url(array|string $names, array $params = [], string $fallback = '#'): string
    {
        foreach ((array) $names as $name) {
            $url = ($this->route)($name, $params);
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        return $fallback;
    }

    // ------------------------------------------------------------------------------------------------
    // The state
    // ------------------------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $vars the view's variables (get_defined_vars() in the view)
     *
     * @return array<string, mixed>
     */
    public function build(array $vars): array
    {
        $user = $vars['user'] ?? ($this->authUser)();
        $wallet = $vars['wallet'] ?? self::get($user, 'wallet');
        $open = $vars['openDraw'] ?? null;
        $next = $vars['upcomingDraw'] ?? null;
        $done = $vars['latestCompletedDraw'] ?? null;
        $bets = $vars['recentBets'] ?? [];
        $extras = is_array($vars['dashboardExtras'] ?? null) ? $vars['dashboardExtras'] : [];

        $level = $this->level($extras);
        $rows = $this->betRows($bets);

        $state = [
            'v' => self::VERSION,
            'user' => $this->user($user, $extras, $level),
            'stats' => $this->stats($user, $wallet, $extras),
            'live' => $this->live($open, $next),
            'results' => $this->results($done, is_object($open) ? $open : $next),
            'upcoming' => $this->upcoming($open, $next),
            'activity' => $this->activity($rows),
            'bets' => $this->wagers($rows),
            'payouts' => $this->payouts(),
            'level' => $level,
            't' => $this->clientStrings(),
        ];

        foreach (['live', 'results', 'upcoming', 'activity', 'bets', 'payouts'] as $key) {
            if (array_key_exists($key, $extras)) {
                $state[$key] = $extras[$key];
            }
        }

        return $state;
    }

    /** @return array<string, string> */
    private function clientStrings(): array
    {
        $out = [];
        foreach (self::CLIENT as $name => $key) {
            $out[$name] = $this->label($key, in_array($key, ['no_recent_wagers', 'place_first_bet', 'not_published', 'not_recorded', 'not_scheduled'], true));
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $extras
     * @param array<string, mixed>|null $level
     *
     * @return array<string, mixed>
     */
    private function user(mixed $user, array $extras, ?array $level): array
    {
        $name = self::text(self::get($user, 'name')) ?? self::text(self::get($user, 'username'));
        $status = self::text(self::get($user, 'status'));
        $statusLabel = $status !== null ? ($this->translate)('player.status_' . $status, []) : null;

        $base = [
            'name' => $name ?? '',
            'username' => self::text(self::get($user, 'username')),
            'initials' => mb_strtoupper(mb_substr($name ?? '?', 0, 1)),
            'tier' => $level['tier'] ?? null,
            'notifications' => max(0, (int) (self::get($user, 'unread_notifications_count') ?? 0)),
            'avatar' => self::text(self::get($user, 'avatar_url')) ?? self::text(self::get($user, 'profile_photo_url')),
            'welcome' => $this->label('welcome_back', true, ['name' => $name ?? $this->label('not_recorded', true)]),
            'subtitle' => $this->label('account_subtitle', 'dash_hero_subtitle'),
            'status' => $status,
            'statusLabel' => $statusLabel ?? $this->label('not_configured', true),
            'statusTone' => self::statusTone($status),
        ];

        if (is_array($extras['user'] ?? null)) {
            $base = array_replace($base, $extras['user']);
        }
        if (array_key_exists('notifications', $extras)) {
            $base['notifications'] = max(0, (int) $extras['notifications']);
        }

        return $base;
    }

    /**
     * @param array<string, mixed> $extras
     *
     * @return array<string, mixed>
     */
    private function stats(mixed $user, mixed $wallet, array $extras): array
    {
        $currency = self::get($wallet, 'currency');
        $balance = self::text(self::get($wallet, 'balance'));
        $money = $this->money;

        $stats = [
            'balance' => $balance,
            'balanceText' => $balance !== null && $currency instanceof BackedEnum
                ? ($money($balance, $currency) ?? $this->label('not_configured', true))
                : $this->label('not_configured', true),
            'currency' => $currency instanceof BackedEnum ? (string) $currency->value : null,
            'balanceDelta' => null,
            'winnings' => null,
            'winningsText' => null,
            'winningsDelta' => null,
            'bets' => $this->betsCount($user),
            'betsDelta' => null,
            'points' => null,
            'pointsDelta' => null,
        ];

        if (is_array($extras['stats'] ?? null)) {
            $stats = array_replace($stats, $extras['stats']);
        }
        if ($stats['winnings'] !== null && $stats['winningsText'] === null) {
            $stats['winningsText'] = $money($stats['winnings'], $currency);
        }

        return $stats;
    }

    private function betsCount(mixed $user): ?int
    {
        if (! is_object($user) || ! method_exists($user, 'bets')) {
            return null;
        }

        try {
            $relation = $user->bets();

            return is_object($relation) && method_exists($relation, 'count') ? (int) $relation->count() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function live(mixed $open, mixed $next): ?array
    {
        $draw = is_object($open) ? $open : (is_object($next) ? $next : null);
        if ($draw === null) {
            return null;
        }

        [$game, $name] = $this->gameParts();
        $isOpen = $draw === $open;

        return [
            'game' => $game,
            'name' => $name,
            'drawNo' => self::text(self::get($draw, 'draw_number')) ?? '',
            'drawAt' => self::iso(self::get($draw, 'scheduled_at')),
            'closesAt' => self::iso(self::get($draw, 'betting_close_at')),
            'status' => $isOpen ? 'open' : 'scheduled',
            'statusLabel' => $isOpen ? $this->label('status_open', true) : $this->label('status_scheduled', true),
            'url' => $this->drawUrl($draw),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function results(mixed $done, mixed $upcoming): array
    {
        $result = is_object($done) ? self::get($done, 'result') : null;
        if (! is_object($done) || ! is_object($result)) {
            return [];
        }

        $first = self::text(self::get($result, 'first_prize'));

        return [[
            'label' => $this->label('game_default'),
            'drawNo' => self::text(self::get($done, 'draw_number')) ?? '',
            'dateAt' => self::iso(self::get($done, 'drawn_at') ?? self::get($done, 'scheduled_at')),
            'balls' => $first !== null && $first !== '' ? mb_str_split($first) : [],
            'nextDrawAt' => is_object($upcoming) ? self::iso(self::get($upcoming, 'scheduled_at')) : null,
            'prizes' => [
                'first' => $first,
                'second' => self::stringList(self::get($result, 'second_prize')),
                'third' => self::stringList(self::get($result, 'third_prize')),
            ],
            'url' => $this->drawUrl($done),
        ]];
    }

    /** @return array<int, array<string, mixed>> */
    private function upcoming(mixed $open, mixed $next): array
    {
        $items = [];
        foreach ([[$open, 'green'], [$next, 'blue']] as [$draw, $tone]) {
            if (! is_object($draw)) {
                continue;
            }
            $items[] = [
                'name' => $this->label('game_default'),
                'drawNo' => self::text(self::get($draw, 'draw_number')) ?? '',
                'at' => self::iso(self::get($draw, 'scheduled_at')),
                'closesAt' => self::iso(self::get($draw, 'betting_close_at')),
                'tone' => $tone,
            ];
        }

        return $items;
    }

    /**
     * One normalised row per bet; activity and the wagers table are both drawn from these.
     *
     * @return array<int, array<string, mixed>>
     */
    private function betRows(mixed $bets): array
    {
        $rows = [];
        if (! is_iterable($bets)) {
            return $rows;
        }

        foreach ($bets as $bet) {
            if (! is_object($bet) && ! is_array($bet)) {
                continue;
            }

            $status = strtolower(self::text(self::get($bet, 'status')) ?? 'pending');
            $currency = self::get($bet, 'currency');
            $items = [];
            $list = self::get($bet, 'items');
            if (is_iterable($list)) {
                foreach ($list as $item) {
                    $number = self::text(self::get($item, 'number'));
                    if ($number !== null) {
                        $items[] = ['number' => $number, 'market' => self::text(self::get($item, 'market')) ?? ''];
                    }
                }
            }

            $drawNo = self::text(self::get($bet, 'draw.draw_number'));
            $created = self::get($bet, 'created_at');

            $rows[] = [
                'ref' => self::text(self::get($bet, 'bet_number'))
                    ?? self::text(self::get($bet, 'ticket.ticket_number'))
                    ?? (self::text(self::get($bet, 'id')) !== null ? '#' . self::text(self::get($bet, 'id')) : ''),
                'draw' => $drawNo !== null ? '#' . $drawNo : $this->label('not_recorded', true),
                'items' => $items,
                'stake' => ($this->money)(self::get($bet, 'stake_amount'), $currency) ?? $this->label('not_configured', true),
                'payout' => ($this->money)(self::get($bet, 'potential_payout'), $currency) ?? $this->label('not_configured', true),
                'status' => $status,
                'statusLabel' => $this->betStatusLabel($status),
                'tone' => match ($status) {
                    'won' => 'ok',
                    'lost' => 'mute',
                    'cancelled' => 'err',
                    default => 'warn',
                },
                'at' => self::iso($created),
                'ago' => is_object($created) && method_exists($created, 'diffForHumans') ? (string) $created->diffForHumans() : '',
            ];
        }

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function activity(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $verb = match ($row['status']) {
                'won' => 'activity_bet_won',
                'lost' => 'activity_bet_lost',
                'cancelled' => 'activity_bet_cancelled',
                default => 'activity_bet_placed',
            };
            $numbers = implode(', ', array_column($row['items'], 'number'));

            $out[] = [
                'type' => $row['status'] === 'won' ? 'win' : 'bet',
                'text' => $this->label($verb) . ($numbers !== '' ? ' · ' . $numbers : ''),
                'ref' => $row['ref'],
                'ago' => $row['ago'],
                'at' => $row['at'],
            ];
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function wagers(array $rows): array
    {
        return array_map(static fn (array $row): array => [
            'ref' => $row['ref'],
            'draw' => $row['draw'],
            'items' => $row['items'],
            'stake' => $row['stake'],
            'payout' => $row['payout'],
            'status' => $row['status'],
            'statusLabel' => $row['statusLabel'],
            'tone' => $row['tone'],
            'at' => $row['at'],
        ], $rows);
    }

    /** @return array<string, string> */
    private function payouts(): array
    {
        $out = [];
        foreach (['3d_direct', '2d_top', '3d_tod'] as $market) {
            $value = ($this->config)('lottery.markets.' . $market . '.payout_multiplier');
            $out[$market] = is_scalar($value) && (string) $value !== '' ? (string) $value : $this->label('not_configured', true);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $extras
     *
     * @return array<string, mixed>|null
     */
    private function level(array $extras): ?array
    {
        $level = $extras['level'] ?? null;
        if (! is_array($level)) {
            return null;
        }

        $tier = self::text($level['tier'] ?? null);
        if ($tier === null || $tier === '') {
            return null;
        }

        return [
            'tier' => $tier,
            'pct' => is_numeric($level['pct'] ?? null) ? max(0, min(100, (int) round((float) $level['pct']))) : 0,
            'next' => self::text($level['next'] ?? null),
        ];
    }

    // ------------------------------------------------------------------------------------------------
    // Small helpers
    // ------------------------------------------------------------------------------------------------

    /** @return array{0: string, 1: string} "Thai Lottery" -> ["Thai", "Lottery"]; one word stays whole. */
    private function gameParts(): array
    {
        $label = $this->label('game_default');
        $pos = strrpos($label, ' ');

        return $pos === false ? [$label, ''] : [substr($label, 0, $pos), substr($label, $pos + 1)];
    }

    private function drawUrl(mixed $draw): ?string
    {
        $id = self::text(self::get($draw, 'id'));

        return $id === null ? null : ($this->route)('player.draws.detail', [$id]);
    }

    private function betStatusLabel(string $status): string
    {
        $hit = ($this->translate)('player.status_' . $status, []);
        if (is_string($hit) && $hit !== '') {
            return $hit;
        }
        if (in_array($status, ['won', 'lost', 'cancelled', 'pending'], true)) {
            return $this->label('status_' . $status);
        }

        return strtoupper($status);
    }

    private static function statusTone(?string $status): string
    {
        return match ($status) {
            null => 'mute',
            'active' => 'ok',
            'suspended', 'blocked', 'banned', 'closed', 'locked', 'frozen', 'self_excluded' => 'err',
            default => 'warn',
        };
    }

    /** @param array<string, mixed> $replace */
    private static function fill(string $text, array $replace): string
    {
        foreach ($replace as $name => $value) {
            $text = str_replace(':' . $name, is_scalar($value) ? (string) $value : '', $text);
        }

        return $text;
    }

    /** Dot-path read over arrays and objects (Eloquent models included); null when anything on the way is missing. */
    private static function get(mixed $target, string $path, mixed $default = null): mixed
    {
        foreach (explode('.', $path) as $segment) {
            if (is_array($target)) {
                if (! array_key_exists($segment, $target)) {
                    return $default;
                }
                $target = $target[$segment];
            } elseif (is_object($target)) {
                try {
                    if (! isset($target->{$segment})) {
                        return $default;
                    }
                    $target = $target->{$segment};
                } catch (Throwable) {
                    return $default;
                }
            } else {
                return $default;
            }

            if ($target === null) {
                return $default;
            }
        }

        return $target;
    }

    private static function text(mixed $value): ?string
    {
        return match (true) {
            $value instanceof BackedEnum => (string) $value->value,
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            $value instanceof Stringable => (string) $value,
            default => null,
        };
    }

    private static function iso(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        if (is_string($value) && trim($value) !== '') {
            try {
                return (new DateTimeImmutable($value))->format(DATE_ATOM);
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /** @return array<int, string> */
    private static function stringList(mixed $value): array
    {
        if ($value instanceof Traversable) {
            $value = iterator_to_array($value, false);
        }
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            $text = self::text($item);
            if ($text !== null && $text !== '') {
                $out[] = $text;
            }
        }

        return $out;
    }
}
