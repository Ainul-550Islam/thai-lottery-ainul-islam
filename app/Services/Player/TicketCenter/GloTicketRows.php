<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

use App\Enums\Currency;
use App\Enums\GloSourceState;
use App\Models\Draw;
use App\Models\DrawResult;
use App\Models\GloPrizeClaim;
use App\Models\GloTicket;
use App\Services\Lottery\GloN3TicketChecker;
use App\Services\Lottery\GloPublicResultService;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * The player's GLO printed tickets (glo_tickets.owner_user_id) as My Tickets rows. READ ONLY: it writes nothing.
 *
 * It decides nothing about prizes itself. The outcome of a ticket comes from the same checkers the public prize
 * verification uses (GloPublicResultService::checkSixDigit for L6, GloN3TicketChecker for N3), and only when the draw's
 * result source is one that can prove a win or a loss (OFFICIAL_SOURCE_VERIFIED or INTERNAL_RECONCILED). A fixture,
 * unconfigured or unavailable source proves nothing, so the ticket stays "pending" (never "not winning").
 *
 *   draw in play (scheduled/open/closed/drawing) -> valid
 *   draw cancelled                               -> cancelled
 *   draw completed, result not provable          -> pending
 *   draw completed, provable, no prize           -> not_winning
 *   draw completed, provable, prize              -> winning
 *
 * "prize" is money, like for operator tickets: the NET amount of a PAID claim (status paid, claimant = the owner). A
 * winning ticket whose claim is not paid yet shows the checker's gross prize on the row, and nothing is added to the
 * "winnings" total until the claim is paid. The platform mints no QR and no download for these tickets (they are GLO's
 * tickets, not the operator's); rows carry issuer "GLO", which gold-tickets.js already renders.
 */
final class GloTicketRows
{
    /** Tickets evaluated for the stat cards; the total still counts every ticket in the window. */
    private const STATS_CAP = 2000;

    /** @var array<int, array{draw: ?Draw, comparable: bool}> */
    private array $drawMemo = [];

    /** @var Closure(string): string */
    private readonly Closure $urlFor;

    public function __construct(
        private readonly GloPublicResultService $results,
        private readonly GloN3TicketChecker $n3,
        ?Closure $urlFor = null,
    ) {
        $this->urlFor = $urlFor ?? static fn (string $reference): string => Route::has('player.tickets.show')
            ? route('player.tickets.show', ['ticket' => $reference])
            : '#';
    }

    public static function wired(): self
    {
        return new self(app(GloPublicResultService::class), app(GloN3TicketChecker::class));
    }

    /** GLO tickets belong to the purchased and history tabs; "saved" and "shared" are operator-ticket features. */
    public function appliesTo(string $tab): bool
    {
        return in_array($tab, [PlayerTicketCenterService::TAB_PURCHASED, PlayerTicketCenterService::TAB_HISTORY], true);
    }

    public function exists(int $userId, ?DateTimeInterface $from, ?DateTimeInterface $to): bool
    {
        return $this->window($userId, $from, $to)->exists();
    }

    public function total(int $userId, ?DateTimeInterface $from, ?DateTimeInterface $to, string $tab, ?string $search): int
    {
        return $this->filtered($userId, $from, $to, $tab, $search)->count();
    }

    /**
     * @return list<array{__ts: int, __id: int, row: array<string, mixed>}> newest first, at most $limit
     */
    public function rows(int $userId, ?DateTimeInterface $from, ?DateTimeInterface $to, string $tab, ?string $search, int $limit): array
    {
        $tickets = $this->filtered($userId, $from, $to, $tab, $search)
            ->with($this->eager())
            ->orderByDesc('glo_tickets.created_at')
            ->orderByDesc('glo_tickets.id')
            ->limit(max(1, $limit))
            ->get();

        return $tickets->map(fn (GloTicket $t): array => [
            '__ts' => $t->created_at?->getTimestamp() ?? 0,
            '__id' => (int) $t->getKey(),
            'row' => $this->project($t, false),
        ])->all();
    }

    /** The detail row of one of the owner's GLO tickets, by its public ticket_reference. */
    public function find(int $userId, string $reference): ?array
    {
        $t = GloTicket::query()
            ->where('glo_tickets.owner_user_id', $userId)
            ->where('glo_tickets.ticket_reference', $reference)
            ->with($this->eager())
            ->first();

        return $t === null ? null : $this->project($t, true);
    }

    /**
     * @return array{total: int, winning: int, pending: int}
     */
    public function counts(int $userId, ?DateTimeInterface $from, ?DateTimeInterface $to): array
    {
        $total = $this->window($userId, $from, $to)->count();
        $winning = 0;
        $pending = 0;

        $tickets = $this->window($userId, $from, $to)->with($this->eager())->orderByDesc('glo_tickets.id')->limit(self::STATS_CAP)->get();
        foreach ($tickets as $t) {
            $status = $this->outcome($t)['status'];
            $winning += $status === TicketCenterStatus::WINNING ? 1 : 0;
            $pending += $status === TicketCenterStatus::PENDING ? 1 : 0;
        }

        return ['total' => $total, 'winning' => $winning, 'pending' => $pending];
    }

    /**
     * NET amounts of PAID claims (status paid, claimant = the owner) for the owner's GLO tickets in the window.
     * GLO pays in THB only; for any other site currency nothing is added.
     *
     * @return list<string>
     */
    public function paidWinnings(int $userId, ?DateTimeInterface $from, ?DateTimeInterface $to, string $siteCurrency): array
    {
        if ($siteCurrency !== Currency::THB->value) {
            return [];
        }

        return GloPrizeClaim::query()
            ->where('glo_prize_claims.claimant_user_id', $userId)
            ->where('glo_prize_claims.status', 'paid')
            ->whereIn('glo_prize_claims.ticket_id', $this->window($userId, $from, $to)->select('glo_tickets.id'))
            ->toBase()
            ->pluck('glo_prize_claims.net_prize')
            ->map(static fn ($v): string => self::dec($v))
            ->all();
    }

    // ------------------------------------------------------------------------------------------------------------

    /** @return Builder<GloTicket> */
    private function window(int $userId, ?DateTimeInterface $from, ?DateTimeInterface $to): Builder
    {
        $q = GloTicket::query()->where('glo_tickets.owner_user_id', $userId);
        if ($from !== null) {
            $q->where('glo_tickets.created_at', '>=', $from);
        }
        if ($to !== null) {
            $q->where('glo_tickets.created_at', '<', $to);
        }

        return $q;
    }

    /** @return Builder<GloTicket> */
    private function filtered(int $userId, ?DateTimeInterface $from, ?DateTimeInterface $to, string $tab, ?string $search): Builder
    {
        $q = $this->window($userId, $from, $to);

        if (! $this->appliesTo($tab)) {
            return $q->whereRaw('1 = 0');
        }

        if ($tab === PlayerTicketCenterService::TAB_HISTORY) {
            $q->whereHas('draw', static function (Builder $draw): void {
                $draw->withTrashed()->whereIn('draws.status', TicketCenterStatus::historyDrawStatuses());
            });
        }

        $search = $search === null ? '' : trim($search);
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $day = TicketCenterSearch::drawDay($search, new DateTimeImmutable());
            $q->where(static function (Builder $m) use ($like, $day): void {
                $m->where('glo_tickets.ticket_number', 'like', $like)
                    ->orWhere('glo_tickets.ticket_reference', 'like', $like)
                    ->orWhereHas('draw', static function (Builder $draw) use ($like): void {
                        $draw->withTrashed()->where('draws.draw_number', 'like', $like);
                    });

                if ($day !== null) {
                    $m->orWhereHas('draw', static function (Builder $draw) use ($day): void {
                        $draw->withTrashed()
                            ->where('draws.scheduled_at', '>=', $day['from'])
                            ->where('draws.scheduled_at', '<', $day['to']);
                    });
                }
            });
        }

        return $q;
    }

    /** @return array<string, Closure> */
    private function eager(): array
    {
        return [
            'draw' => static fn ($q) => $q->withTrashed(),
            'claims',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function project(GloTicket $t, bool $withNumbers): array
    {
        $outcome = $this->outcome($t);
        $product = strtolower((string) $t->product);
        $game = $product === 'n3' ? 'GLO N3' : 'GLO L6';
        $symbol = (Currency::tryFrom((string) ($t->currency ?? '')) ?? Currency::THB)->symbol();

        $row = [
            'id' => (string) $t->ticket_reference,
            'number' => (string) $t->ticket_number,
            'game' => $game,
            'issuer' => 'GLO',
            'drawAt' => $t->draw?->scheduled_at?->toIso8601String(),
            'purchasedAt' => $t->created_at?->toIso8601String(),
            'price' => self::dec($t->price),
            'prize' => $outcome['prize'],
            'status' => $outcome['status'],
            'url' => ($this->urlFor)((string) $t->ticket_reference),
            'currency' => $symbol,
        ];

        if ($withNumbers) {
            $series = (string) ($t->set_series ?? '');
            $row['numbers'] = [['market' => $series === '' ? $game : $game.' · set '.$series, 'number' => (string) $t->ticket_number]];
        }

        return $row;
    }

    /**
     * @return array{status: string, prize: string}
     */
    private function outcome(GloTicket $t): array
    {
        $none = '0.00';
        $draw = $t->draw;
        if (! $draw instanceof Draw) {
            return ['status' => TicketCenterStatus::PENDING, 'prize' => $none];
        }

        $drawStatus = $draw->status instanceof \BackedEnum ? (string) $draw->status->value : (string) $draw->status;
        if ($drawStatus === TicketCenterStatus::DRAW_CANCELLED) {
            return ['status' => TicketCenterStatus::CANCELLED, 'prize' => $none];
        }
        if ($drawStatus !== TicketCenterStatus::DRAW_SETTLED) {
            return ['status' => in_array($drawStatus, TicketCenterStatus::DRAW_IN_PLAY, true) ? TicketCenterStatus::VALID : TicketCenterStatus::PENDING, 'prize' => $none];
        }

        if (! $this->comparable($draw)) {
            return ['status' => TicketCenterStatus::PENDING, 'prize' => $none];
        }

        try {
            $check = strtolower((string) $t->product) === 'n3'
                ? $this->n3->check((int) $draw->getKey(), (string) $t->ticket_number)
                : $this->results->checkSixDigit((string) $t->ticket_number, (string) $draw->getKey());
        } catch (Throwable $e) {
            Log::warning('GLO ticket outcome could not be read; shown as pending.', ['glo_ticket_id' => $t->getKey(), 'error' => $e->getMessage()]);

            return ['status' => TicketCenterStatus::PENDING, 'prize' => $none];
        }

        if (! (bool) ($check['won'] ?? false)) {
            return ['status' => TicketCenterStatus::NOT_WINNING, 'prize' => $none];
        }

        $paid = $t->claims->first(static function (GloPrizeClaim $c) use ($t): bool {
            $status = $c->status instanceof \BackedEnum ? (string) $c->status->value : (string) $c->status;

            return $status === 'paid' && (int) $c->claimant_user_id === (int) $t->owner_user_id;
        });

        return [
            'status' => TicketCenterStatus::WINNING,
            'prize' => $paid instanceof GloPrizeClaim ? self::dec($paid->net_prize) : self::dec($check['total_prize'] ?? null),
        ];
    }

    private function comparable(Draw $draw): bool
    {
        $id = (int) $draw->getKey();
        if (! isset($this->drawMemo[$id])) {
            $result = DrawResult::query()->where('draw_id', $id)->first();
            $source = $result === null ? GloSourceState::Unavailable->value : $this->results->sourceStateFor($result, $draw);
            $this->drawMemo[$id] = [
                'draw' => $draw,
                'comparable' => in_array($source, [GloSourceState::OfficialSourceVerified->value, GloSourceState::InternalReconciled->value], true),
            ];
        }

        return $this->drawMemo[$id]['comparable'];
    }

    private static function dec(mixed $v): string
    {
        $s = is_scalar($v) ? trim((string) $v) : '';

        return preg_match('/^\d+(\.\d+)?$/', $s) === 1 ? bcadd($s, '0', 2) : '0.00';
    }
}
