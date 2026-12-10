<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

use App\Enums\BetStatus;
use App\Enums\Currency;
use App\Enums\GloSavedTicketStatus;
use App\Enums\NotificationStatus;
use App\Enums\TicketShareStatus;
use App\Enums\TicketStatus;
use App\Models\Bet;
use App\Models\GloSavedTicket;
use App\Models\TicketSave;
use App\Models\TicketShareLink;
use App\Models\Notification;
use App\Models\Ticket;
use App\Models\TicketShare;
use App\Models\User;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;
use App\Enums\TicketVerificationStatus;
use App\Services\Ticket\TicketQrVerificationService;
use App\Services\Player\Shell\VipTierResolver;
use Illuminate\Support\Facades\Log;

/**
 * "My Tickets Center" - a READ MODEL over the tickets the player bought. No writes, ever.
 *
 * Builds the TicketCenterState object that resources/js/gold-tickets.js renders (api.v1.player.tickets
 * for the list tabs, api.v1.player.tickets.show for one ticket).
 *
 * WHAT A "TICKET" IS HERE
 * App\Models\Ticket: the operator's digital betting receipt, one per purchase, grouping the bets the
 * player submitted for one draw. GLO printed tickets (glo_tickets, L6/N3) are a different product with
 * a different checker and are deliberately NOT read here: PrizeVerificationService keeps the two
 * products apart on purpose, and a receipt is therefore never labelled as a GLO ticket.
 *
 * THE TABS (each is its own page in the UI)
 *   purchased   every ticket of the player in the date range
 *   saved       tickets the player saved (glo_saved_tickets.status = active)
 *   shared      tickets with a usable share link: stored active AND not past expires_at (the same
 *               rule as TicketShare::effectiveStatus())
 *   history     tickets that can no longer change: cancelled / expired, or the draw is completed /
 *               cancelled
 *   verification  no list; the page only needs the header, the stat cards and the checker it embeds
 *
 * THE FOUR STAT CARDS describe all of the player's tickets in the selected date range, whatever the
 * tab. They are real counts: the winning definition is MyBetsQueryService::winningScope() (bet won AND
 * actual_payout > 0), pending/valid/not-winning come from TicketCenterStatus, and each percentage
 * delta compares with the immediately preceding window of equal length and is null when that window is
 * empty or the range is "all" (never computed against zero).
 *
 * OWNERSHIP
 * Every query starts from tickets.user_id = the caller, the nested bets are constrained to the same
 * user_id (as TicketController does), and a ticket that is not the caller's is "not found" exactly like
 * one that does not exist.
 *
 * MONEY
 * Decimal strings and bcmath only (see TicketCenterProjector). The stat "winnings" is summed over the
 * site currency only, because the card carries a single currency symbol; each ticket row carries its own
 * currency symbol, so an amount is never shown under the wrong symbol.
 */
final class PlayerTicketCenterService
{
    public const TAB_PURCHASED = 'purchased';

    public const TAB_SAVED = 'saved';

    public const TAB_SHARED = 'shared';

    public const TAB_HISTORY = 'history';

    public const TAB_VERIFICATION = 'verification';

    public const DEFAULT_PER_PAGE = 10;

    public const MAX_PER_PAGE = 50;

    /** Most rows one CSV export carries (newest first); the endpoint says when the list was cut. */
    public const EXPORT_MAX = 1000;

    /**
     * The purchase moment shown to the player and used for the date range. issued_at is set when the
     * receipt is issued; created_at is the row's own timestamp and covers a receipt without it.
     */
    private const PURCHASED_AT = 'COALESCE(tickets.issued_at, tickets.created_at)';

    /** @var Closure(string): string */
    private readonly Closure $urlFor;

    /** @var Closure(string): string */
    private readonly Closure $downloadUrlFor;

    /**
     * @param  Closure(string): string|null  $urlFor  maps a ticket number to the URL of its details page.
     *                                               The default is the named route player.tickets.show;
     *                                               the seam exists so the service can run without an HTTP kernel.
     */
    public function __construct(
        ?Closure $urlFor = null,
        private readonly ?TicketQrVerificationService $qr = null,
        ?Closure $downloadUrlFor = null,
        private readonly ?GloTicketRows $glo = null,
    ) {
        $this->urlFor = $urlFor ?? static fn (string $ticketNumber): string => Route::has('player.tickets.show')
            ? route('player.tickets.show', ['ticket' => $ticketNumber])
            : '#';
        // '' = no download link (the key is then omitted). Constructed without a kernel (unit tests) nothing is linked.
        $this->downloadUrlFor = $downloadUrlFor ?? static fn (string $ticketNumber): string => Route::has('player.tickets.download')
            ? route('player.tickets.download', ['ticket' => $ticketNumber])
            : '';
    }

    /**
     * @return list<string>
     */
    public static function tabs(): array
    {
        return [
            self::TAB_PURCHASED,
            self::TAB_SAVED,
            self::TAB_SHARED,
            self::TAB_HISTORY,
            self::TAB_VERIFICATION,
        ];
    }

    /**
     * One page of the list tabs (or just the header and stats for the verification tab).
     *
     * @return array<string, mixed> TicketCenterState
     */
    public function index(
        User $user,
        string $tab,
        TicketCenterRange $range,
        int $page = 1,
        int $perPage = self::DEFAULT_PER_PAGE,
        ?string $search = null,
        ?DateTimeImmutable $now = null,
    ): array {
        $now ??= new DateTimeImmutable();
        $userId = (int) $user->getKey();

        $state = $this->header($user, $range, $now);

        if ($tab === self::TAB_VERIFICATION) {
            return $state;
        }

        ['from' => $from, 'to' => $to] = $range->window($now);

        $query = $this->baseQuery($userId, $from, $to)->with($this->eagerLoads($userId));

        $this->applyTab($query, $tab, $userId, $now);
        $this->applySearch($query, $search, $userId, $now);

        $perPage = max(1, min($perPage, self::MAX_PER_PAGE));
        $page = max(1, $page);

        // A player with GLO printed tickets gets them merged into the same newest-first list (issuer "GLO"); a player
        // without any takes the unchanged path below.
        if ($this->glo !== null && $this->glo->appliesTo($tab) && $this->glo->exists($userId, $from, $to)) {
            return $this->indexWithGlo($state, $query, $userId, $tab, $from, $to, $search, $page, $perPage);
        }

        $paginator = $query
            ->orderByRaw(self::PURCHASED_AT.' DESC')
            ->orderByDesc('tickets.id')
            ->paginate(perPage: $perPage, page: $page);

        $state['tickets'] = array_map(
            fn (Ticket $ticket): array => $this->project($ticket, withNumbers: false),
            $paginator->items(),
        );
        $state['page'] = [
            'current' => $paginator->currentPage(),
            'last' => $paginator->lastPage(),
            'total' => $paginator->total(),
        ];

        return $state;
    }

    /**
     * The rows behind "Download Tickets": the same query, tab, range and search as index(), newest purchase first, at most
     * EXPORT_MAX rows (one more is read, only to tell whether the list was cut). No QR is minted: the CSV has no use for it.
     * The verification page has no list of its own, so its export is the purchased list.
     *
     * @return array{rows: list<array<string, mixed>>, truncated: bool}
     */
    public function exportRows(
        User $user,
        string $tab,
        TicketCenterRange $range,
        ?string $search = null,
        ?DateTimeImmutable $now = null,
    ): array {
        $now ??= new DateTimeImmutable();
        $userId = (int) $user->getKey();

        if (! in_array($tab, [self::TAB_PURCHASED, self::TAB_SAVED, self::TAB_SHARED, self::TAB_HISTORY], true)) {
            $tab = self::TAB_PURCHASED;
        }

        ['from' => $from, 'to' => $to] = $range->window($now);

        $query = $this->baseQuery($userId, $from, $to)->with($this->eagerLoads($userId));

        $this->applyTab($query, $tab, $userId, $now);
        $this->applySearch($query, $search, $userId, $now);

        $take = self::EXPORT_MAX + 1;

        if ($this->glo !== null && $this->glo->appliesTo($tab) && $this->glo->exists($userId, $from, $to)) {
            $rows = $this->indexWithGlo([], $query, $userId, $tab, $from, $to, $search, 1, $take, withQr: false)['tickets'];
        } else {
            $rows = $query
                ->orderByRaw(self::PURCHASED_AT.' DESC')
                ->orderByDesc('tickets.id')
                ->limit($take)
                ->get()
                ->map(fn (Ticket $ticket): array => $this->project($ticket, withNumbers: false, withQr: false))
                ->all();
        }

        return ['rows' => array_slice($rows, 0, self::EXPORT_MAX), 'truncated' => count($rows) > self::EXPORT_MAX];
    }

    /**
     * One ticket of the caller, by its ticket_number, with every selected number. Null when it does not
     * exist or belongs to somebody else (the caller cannot tell which).
     *
     * @return array<string, mixed>|null TicketCenterState with `ticket` instead of `tickets`
     */
    /**
     * Page $page of the operator tickets and the GLO tickets together, newest purchase first (ties: operator before GLO,
     * then the higher id). Each source is read down to the end of the requested page and merged, so the page and the total
     * are exact.
     *
     * @param  Builder<Ticket>  $query
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function indexWithGlo(array $state, Builder $query, int $userId, string $tab, ?DateTimeInterface $from, ?DateTimeInterface $to, ?string $search, int $page, int $perPage, bool $withQr = true): array
    {
        $need = $page * $perPage;
        $operatorTotal = (clone $query)->count();
        $operator = $query->orderByRaw(self::PURCHASED_AT.' DESC')->orderByDesc('tickets.id')->limit($need)->get();
        $gloTotal = $this->glo->total($userId, $from, $to, $tab, $search);

        $merged = [];
        foreach ($operator as $ticket) {
            $at = $ticket->issued_at ?? $ticket->created_at;
            $merged[] = ['ts' => $at?->getTimestamp() ?? 0, 'rank' => 0, 'id' => (int) $ticket->getKey(), 'ticket' => $ticket];
        }
        foreach ($this->glo->rows($userId, $from, $to, $tab, $search, $need) as $g) {
            $merged[] = ['ts' => $g['__ts'], 'rank' => 1, 'id' => $g['__id'], 'row' => $g['row']];
        }
        usort($merged, static fn (array $a, array $b): int => [$b['ts'], $a['rank'], $b['id']] <=> [$a['ts'], $b['rank'], $a['id']]);

        $state['tickets'] = array_map(
            fn (array $m): array => isset($m['ticket']) ? $this->project($m['ticket'], withNumbers: false, withQr: $withQr) : $m['row'],
            array_slice($merged, ($page - 1) * $perPage, $perPage),
        );
        $total = $operatorTotal + $gloTotal;
        $state['page'] = ['current' => $page, 'last' => max(1, (int) ceil($total / $perPage)), 'total' => $total];

        return $state;
    }

    public function show(
        User $user,
        string $ticketNumber,
        TicketCenterRange $range,
        ?DateTimeImmutable $now = null,
    ): ?array {
        $now ??= new DateTimeImmutable();
        $userId = (int) $user->getKey();

        $ticket = Ticket::query()
            ->where('tickets.user_id', $userId)
            ->where('tickets.ticket_number', $ticketNumber)
            ->with($this->eagerLoads($userId))
            ->first();

        if (! $ticket instanceof Ticket) {
            $glo = $this->glo?->find($userId, $ticketNumber);
            if ($glo === null) {
                return null;
            }

            $state = $this->header($user, $range, $now);
            $state['ticket'] = $glo;

            return $state;
        }

        $row = $this->project($ticket, withNumbers: true);

        // v4 add-on: the player's own Save / Share state of this ticket (saved, share), only when the add-on is installed
        if ($this->keepersInstalled()) {
            $row += TicketKeepState::for($userId, (int) $ticket->getKey(), $now);
        }

        $state = $this->header($user, $range, $now);
        $state['ticket'] = $row;

        return $state;
    }

    /**
     * One operator ticket of the caller as the list / details rows have it (with its selected numbers), without the header block and
     * without a QR code. Null when it does not exist or is not theirs. Used by the public share page's presenter.
     *
     * @return array<string, mixed>|null
     */
    public function ticketRow(User $user, string $ticketNumber): ?array
    {
        $userId = (int) $user->getKey();

        $ticket = Ticket::query()
            ->where('tickets.user_id', $userId)
            ->where('tickets.ticket_number', $ticketNumber)
            ->with($this->eagerLoads($userId))
            ->first();

        return $ticket instanceof Ticket ? $this->project($ticket, withNumbers: true, withQr: false) : null;
    }

    /** True when the v4 Save / Share add-on (its classes and its two tables) is installed; the core works without it. */
    private function keepersInstalled(): bool
    {
        return class_exists(TicketKeepState::class) && TicketKeepState::ready();
    }

    // ------------------------------------------------------------------------------------------
    // state pieces
    // ------------------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function header(User $user, TicketCenterRange $range, DateTimeImmutable $now): array
    {
        $site = Currency::site();

        return [
            'user' => $this->shellUser($user),
            'currency' => $site->symbol(),
            'range' => $range->key,
            'stats' => $this->stats((int) $user->getKey(), $range, $site, $now),
        ];
    }

    /**
     * The same shape the dashboard's `user` block has. The tier is the VIP level the operator defined in config/vip.php
     * that the player's real lifetime spend reaches, and null while no levels are defined (nothing is invented); the
     * notification badge is the real unread count of the same rows GET /v1/notifications lists.
     *
     * @return array<string, mixed>
     */
    private function shellUser(User $user): array
    {
        $name = (string) ($user->name ?? $user->username ?? '');

        $unread = Notification::query()
            ->where('user_id', $user->getKey())
            ->whereIn('status', [
                NotificationStatus::Queued->value,
                NotificationStatus::Sent->value,
                NotificationStatus::Delivered->value,
            ])
            ->whereNull('read_at')
            ->count();

        $shell = [
            'name' => $name,
            'initials' => mb_strtoupper(mb_substr($name, 0, 1)),
            'tier' => $this->vipTier($user),
            'notifications' => $unread,
        ];

        $avatar = trim((string) ($user->avatar_url ?? ''));

        if (str_starts_with($avatar, 'https://') || (str_starts_with($avatar, '/') && ! str_starts_with($avatar, '//'))) {
            $shell['avatar'] = $avatar;
        }

        return $shell;
    }

    /**
     * The VIP tier name for the header, or null. Lifetime spend = the sum of total_amount of the player's confirmed
     * tickets in the site currency (a cancelled ticket was never spent). With no valid level configured nothing is
     * queried at all.
     */
    private function vipTier(User $user): ?string
    {
        $configured = config('vip.levels', []);
        $levels = VipTierResolver::normalise($configured);

        if (is_array($configured) && count($levels) !== count($configured)) {
            Log::warning('config/vip.php: '.(count($configured) - count($levels)).' VIP level(s) are malformed and were ignored.');
        }

        if ($levels === []) {
            return null;
        }

        $spend = Ticket::query()
            ->where('tickets.user_id', $user->getKey())
            ->where('tickets.status', TicketStatus::Confirmed->value)
            ->where('tickets.currency', Currency::site()->value)
            ->sum('tickets.total_amount');

        return VipTierResolver::resolve($levels, $spend)['name'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function stats(int $userId, TicketCenterRange $range, Currency $site, DateTimeImmutable $now): array
    {
        ['from' => $from, 'to' => $to] = $range->window($now);
        $current = $this->counts($userId, $from, $to);

        $previousWindow = $range->previousWindow($now);
        $previous = $previousWindow === null
            ? null
            : $this->counts($userId, $previousWindow['from'], $previousWindow['to']);

        $paid = Bet::query()
            ->where('bets.user_id', $userId)
            ->where('bets.status', BetStatus::Won->value)
            ->where('bets.actual_payout', '>', 0)
            ->where('bets.currency', $site->value)
            ->whereIn('bets.ticket_id', $this->baseQuery($userId, $from, $to)->select('tickets.id'))
            ->toBase()
            ->pluck('bets.actual_payout');

        return [
            'total' => $current['total'],
            'totalDelta' => $previous === null ? null : TicketCenterProjector::delta($current['total'], $previous['total']),
            'winning' => $current['winning'],
            'winningDelta' => $previous === null ? null : TicketCenterProjector::delta($current['winning'], $previous['winning']),
            'pending' => $current['pending'],
            'pendingDelta' => $previous === null ? null : TicketCenterProjector::delta($current['pending'], $previous['pending']),
            'winnings' => TicketCenterProjector::sumDecimal(array_merge($paid->all(), $this->glo?->paidWinnings($userId, $from, $to, $site->value) ?? [])),
        ];
    }

    /**
     * @return array{total: int, winning: int, pending: int}
     */
    private function counts(int $userId, ?DateTimeInterface $from, ?DateTimeInterface $to): array
    {
        $paidWin = $this->paidWin($userId);

        $total = $this->baseQuery($userId, $from, $to)->count();

        $winning = $this->baseQuery($userId, $from, $to)
            ->where('tickets.status', TicketStatus::Confirmed->value)
            ->whereHas('bets', $paidWin)
            ->count();

        // The complement of TicketCenterStatus::resolve(): a status the mapper does not decide on, or a
        // confirmed ticket without a paid win whose draw is missing / not one the mapper knows.
        $pending = $this->baseQuery($userId, $from, $to)
            ->where(function (Builder $any) use ($paidWin): void {
                $any->whereNotIn('tickets.status', TicketCenterStatus::knownTicketStatuses())
                    ->orWhere(function (Builder $confirmed) use ($paidWin): void {
                        $confirmed->where('tickets.status', TicketStatus::Confirmed->value)
                            ->whereDoesntHave('bets', $paidWin)
                            ->whereDoesntHave('draw', static function (Builder $draw): void {
                                $draw->withTrashed()->whereIn('draws.status', TicketCenterStatus::knownDrawStatuses());
                            });
                    });
            })
            ->count();

        $counts = ['total' => $total, 'winning' => $winning, 'pending' => $pending];
        if ($this->glo !== null) {
            $g = $this->glo->counts($userId, $from, $to);
            foreach ($counts as $k => $v) {
                $counts[$k] = $v + $g[$k];
            }
        }

        return $counts;
    }

    // ------------------------------------------------------------------------------------------
    // queries
    // ------------------------------------------------------------------------------------------

    /**
     * The caller's tickets in the half-open window [from, to).
     *
     * @return Builder<Ticket>
     */
    private function baseQuery(int $userId, ?DateTimeInterface $from, ?DateTimeInterface $to): Builder
    {
        $query = Ticket::query()->where('tickets.user_id', $userId);

        if ($from !== null) {
            $query->whereRaw(self::PURCHASED_AT.' >= ?', [$from]);
        }

        if ($to !== null) {
            $query->whereRaw(self::PURCHASED_AT.' < ?', [$to]);
        }

        return $query;
    }

    /**
     * The single definition of "paid win" (MyBetsQueryService::winningScope()), scoped to the caller.
     *
     * @return Closure(Builder): void
     */
    private function paidWin(int $userId): Closure
    {
        return static function (Builder $bets) use ($userId): void {
            $bets->where('bets.user_id', $userId)
                ->where('bets.status', BetStatus::Won->value)
                ->where('bets.actual_payout', '>', 0);
        };
    }

    /**
     * @return array<string, Closure>
     */
    private function eagerLoads(int $userId): array
    {
        return [
            // A soft-deleted draw must not turn the ticket's draw date into "unknown".
            'draw' => static fn ($draw) => $draw->withTrashed(),
            // Bets are constrained to the caller even though they belong to the caller's ticket.
            'bets' => static fn ($bets) => $bets->where('bets.user_id', $userId)->orderBy('bets.id'),
            'bets.items' => static fn ($items) => $items->orderBy('bet_items.id'),
        ];
    }

    /**
     * @param  Builder<Ticket>  $query
     */
    private function applyTab(Builder $query, string $tab, int $userId, DateTimeImmutable $now): void
    {
        match ($tab) {
            self::TAB_SAVED => $query->where(function (Builder $saved) use ($userId): void {
                $saved->whereIn(
                    'tickets.id',
                    GloSavedTicket::query()
                        ->select('glo_saved_tickets.ticket_id')
                        ->where('glo_saved_tickets.user_id', $userId)
                        ->where('glo_saved_tickets.status', GloSavedTicketStatus::Active->value),
                );

                // v4 add-on: the tickets the player saved with the "Save ticket" button (ticket_saves)
                if ($this->keepersInstalled()) {
                    $saved->orWhereIn('tickets.id', TicketSave::query()->select('ticket_saves.ticket_id')->where('ticket_saves.user_id', $userId));
                }
            }),
            self::TAB_SHARED => $query->where(function (Builder $shared) use ($userId, $now): void {
                $shared->whereIn(
                    'tickets.id',
                    TicketShare::query()
                        ->select('ticket_shares.ticket_id')
                        ->where('ticket_shares.user_id', $userId)
                        ->where('ticket_shares.status', TicketShareStatus::Active->value)
                        ->where(static function (Builder $live) use ($now): void {
                            $live->whereNull('ticket_shares.expires_at')
                                ->orWhere('ticket_shares.expires_at', '>', $now);
                        }),
                );

                // v4 add-on: the tickets the player shared with the "Share ticket" button (ticket_share_links, live ones only)
                if ($this->keepersInstalled()) {
                    $shared->orWhereIn('tickets.id', TicketShareLink::query()->select('ticket_share_links.ticket_id')->where('ticket_share_links.user_id', $userId)->live($now));
                }
            }),
            self::TAB_HISTORY => $query->where(static function (Builder $final): void {
                $final->whereIn('tickets.status', TicketCenterStatus::TICKET_CANCELLED)
                    ->orWhereHas('draw', static function (Builder $draw): void {
                        $draw->withTrashed()->whereIn('draws.status', TicketCenterStatus::historyDrawStatuses());
                    });
            }),
            default => null,
        };
    }

    /**
     * Header search: ticket number or draw number (contains), a selected number (exact, so leading
     * zeros keep their meaning), or a DRAW DATE ("16 Nov 2025", "2025-11-16", "16/11/2025": every draw
     * scheduled on that calendar day, see TicketCenterSearch). The term is already restricted to
     * letters, digits, space . _ - / , by the request; LIKE wildcards are escaped anyway so "_" and "%"
     * match themselves.
     *
     * @param  Builder<Ticket>  $query
     */
    private function applySearch(Builder $query, ?string $search, int $userId, DateTimeImmutable $now): void
    {
        if ($search === null || $search === '') {
            return;
        }

        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
        $day = TicketCenterSearch::drawDay($search, $now);

        $query->where(static function (Builder $match) use ($like, $search, $userId, $day): void {
            $match->whereRaw("tickets.ticket_number LIKE ? ESCAPE '!'", [$like])
                ->orWhereHas('draw', static function (Builder $draw) use ($like): void {
                    $draw->withTrashed()->whereRaw("draws.draw_number LIKE ? ESCAPE '!'", [$like]);
                })
                ->orWhereHas('bets', static function (Builder $bets) use ($search, $userId): void {
                    $bets->where('bets.user_id', $userId)
                        ->whereHas('items', static function (Builder $items) use ($search): void {
                            $items->where('bet_items.number', $search);
                        });
                });

            if ($day !== null) {
                $match->orWhereHas('draw', static function (Builder $draw) use ($day): void {
                    $draw->withTrashed()
                        ->where('draws.scheduled_at', '>=', $day['from'])
                        ->where('draws.scheduled_at', '<', $day['to']);
                });
            }
        });
    }

    // ------------------------------------------------------------------------------------------
    // projection
    // ------------------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function project(Ticket $ticket, bool $withNumbers, bool $withQr = true): array
    {
        $draw = $ticket->draw;
        $purchasedAt = $ticket->issued_at ?? $ticket->created_at;

        $facts = [
            'ticket_number' => (string) $ticket->ticket_number,
            'status' => (string) ($ticket->status?->value ?? ''),
            'total_amount' => $ticket->total_amount,
            'currency_symbol' => $ticket->currency?->symbol(),
            'purchased_at' => $purchasedAt?->toIso8601String(),
            'draw' => $draw === null ? null : [
                'status' => $draw->status?->value,
                'scheduled_at' => $draw->scheduled_at?->toIso8601String(),
                'type' => $draw->type?->value,
                'type_label' => $draw->type?->label(),
                'game_name' => $this->gameName($draw->game_type ?? null),
            ],
            'bets' => [],
        ];

        foreach ($ticket->bets as $bet) {
            $items = [];

            foreach ($bet->items as $item) {
                $items[] = [
                    'number' => (string) $item->number,
                    'position' => $item->position === null ? null : (string) $item->position,
                ];
            }

            $facts['bets'][] = [
                'type' => $bet->type?->value,
                'type_label' => $bet->type?->label(),
                'status' => (string) ($bet->status?->value ?? ''),
                'actual_payout' => $bet->actual_payout,
                'items' => $items,
            ];
        }

        $row = TicketCenterProjector::ticket($facts, ($this->urlFor)((string) $ticket->ticket_number), $withNumbers);

        $download = ($this->downloadUrlFor)((string) $ticket->ticket_number);
        if ($download !== '') {
            $row['downloadUrl'] = $download;
        }

        $qr = $withQr ? $this->qrPayloadFor($ticket, max(60, (int) config('ticket_verification.qr_ttl_seconds', 900))) : null;
        if ($qr !== null) {
            $row['qr'] = $qr;
        }

        return $row;
    }

    /**
     * The service as the application uses it: QR minting wired to the real TicketQrVerificationService. (A constructor
     * parameter with a default that is not explicitly bound is NOT injected by Laravel's container, so callers that want
     * the QR use this factory; `new PlayerTicketCenterService()` stays a kernel-free read model without a QR.)
     */
    public static function wired(): self
    {
        return new self(null, app(TicketQrVerificationService::class), null, GloTicketRows::wired());
    }

    /**
     * One projected ticket row (the same shape the list and the detail page use), for callers that already hold the
     * ticket with its draw and its own bets loaded, such as the PDF download.
     *
     * @return array<string, mixed>
     */
    public function row(Ticket $ticket, bool $withNumbers = true): array
    {
        return $this->project($ticket, $withNumbers);
    }

    /**
     * The signed QR payload of an operator ticket, as the JSON text TicketBarcodeService recognises as an operator
     * envelope (TicketQrVerificationService::attest). null when no service is wired, or when the ticket is in a state
     * verify() refuses (cancelled, expired, invalid): a QR that can only fail is not shown. Minting writes nothing; the
     * nonce is spent only when somebody verifies the code. The QR expires after $ttlSeconds.
     */
    public function qrPayloadFor(Ticket $ticket, int $ttlSeconds): ?string
    {
        if ($this->qr === null || $ticket->status === null) {
            return null;
        }

        $verdict = TicketVerificationStatus::fromTicketStatus($ticket->status);
        if (in_array($verdict, [TicketVerificationStatus::Cancelled, TicketVerificationStatus::Expired, TicketVerificationStatus::Invalid], true)) {
            return null;
        }

        $attestation = $this->qr->attest($ticket, null, now()->addSeconds($ttlSeconds)->toIso8601String());

        return json_encode($attestation, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * The operator-supplied display name of a configured game (config/lottery_games.php), when the draw
     * carries a game code and the name is real text rather than a REQUIRED_INPUT placeholder.
     */
    private function gameName(mixed $gameType): ?string
    {
        if (! is_string($gameType) || $gameType === '') {
            return null;
        }

        $name = config('lottery_games.games.'.$gameType.'.name');

        return is_string($name) && $name !== '' && $name !== 'REQUIRED_INPUT' ? $name : null;
    }
}
