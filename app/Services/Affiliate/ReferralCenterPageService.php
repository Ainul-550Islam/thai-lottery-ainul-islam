<?php

declare(strict_types=1);

namespace App\Services\Affiliate;

use App\Models\Agent;
use App\Models\ReferralLinkClick;
use App\Models\User;
use App\Services\Compliance\RealMoneyGate;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The page payload of the Referral & Affiliate Center: the `$referral` array the seven server-rendered pages draw.
 *
 * ONE OWNER PER JOB
 *  - Every figure that GET /api/v1/me/referral-center also serves (link, referral and click counts, commission
 *    rate, lifetime / pending / available commission, masked referral list) comes from ReferralCenterService, so a
 *    page can never disagree with the API or with the dashboard summary.
 *  - This class adds only what a page needs on top: chart series per period, the username search with page links,
 *    the latest commissions and the payout button's state. It shapes numbers for display; it moves no money.
 *  - Paying out is NOT done here. The Request Payout button calls the existing endpoint
 *    POST /api/v1/me/referral-center/payout-requests, which delegates to the canonical withdrawal flow. The button
 *    is offered only while that flow can take a NEW request (see withdrawalsOpen()).
 *  - No claim is ever a literal on a page. Every fact the copy states (the "earn up to X%" headline, the payout
 *    minimum, whether payouts are open, the support hours, what "active" means, what the commission is applied to)
 *    comes from the `program` block below, i.e. from the system's own rules and published settings, and a fact
 *    that is not configured is simply not stated.
 *
 * MONEY: every amount is a decimal string and every sum is bcmath. A chart point's `y` is the only JSON number.
 *
 * PRIVACY: the owner is always the signed-in member (agentFor()); no request value selects whose data is read, and
 * referred members only ever appear masked.
 */
final class ReferralCenterPageService
{
    /** Every block a page can ask for. */
    public const SECTIONS = ['link', 'stats', 'earnings', 'commission', 'users', 'team'];

    public function __construct(
        private readonly ReferralCenterService $center,
        private readonly AffiliateCommissionDisplayService $display,
        private readonly RealMoneyGate $realMoney,
    ) {}

    /**
     * @param  list<string>  $sections  which blocks to build (see SECTIONS); `api` and `program` are always present
     * @return array<string, mixed>
     */
    public function payload(
        User $member,
        ReferralCenterPageQuery $query,
        array $sections = self::SECTIONS,
        ?CarbonInterface $now = null,
    ): array {
        $want = array_flip($sections);
        $pointInTime = $now !== null ? Carbon::instance($now->toDateTime()) : Carbon::now();
        $today = DateTimeImmutable::createFromInterface($pointInTime)->setTime(0, 0, 0);
        $agent = $this->center->agentFor($member);

        $overview = isset($want['link']) || isset($want['stats']) || isset($want['commission'])
            ? $this->center->overviewFor($member, $pointInTime)
            : null;

        $program = $this->program();
        $payload = ['api' => ['payout' => $this->payoutUrl()], 'program' => $program];

        if (isset($want['link']) && $overview !== null) {
            $payload['link'] = $this->link($agent, $overview);
        }
        if (isset($want['stats']) && $overview !== null) {
            $payload['stats'] = $this->stats($agent, $overview, $query, $today);
        }
        if (isset($want['commission']) && $overview !== null) {
            $payload['commission'] = $this->commission($agent, $overview, $program);
        }
        if (isset($want['earnings'])) {
            $payload['earnings'] = $this->earnings($agent, $query, $today);
        }
        if (isset($want['users'])) {
            $payload['users'] = $this->users($member, $agent, $query, $pointInTime);
        }
        if (isset($want['team'])) {
            $payload['team'] = $this->team($member, $agent, $pointInTime);
        }

        return $payload;
    }

    // ------------------------------------------------------------------ blocks

    /**
     * A member who is not enrolled as an agent has no referral link: the pages show an empty state instead of a
     * link that would never attribute anyone.
     *
     * @param  array<string, mixed>  $overview
     * @return array{url: string|null, code: string|null}
     */
    private function link(?Agent $agent, array $overview): array
    {
        if (! $agent instanceof Agent) {
            return ['url' => null, 'code' => null];
        }

        return ['url' => (string) $overview['referral_url'], 'code' => (string) $overview['referral_code']];
    }

    /**
     * @param  array<string, mixed>  $overview
     * @return array<string, mixed>
     */
    private function stats(?Agent $agent, array $overview, ReferralCenterPageQuery $query, DateTimeImmutable $today): array
    {
        $empty = [
            'total' => 0, 'active' => 0, 'commission' => '0.00', 'clicks' => 0, 'signups' => 0,
            'period' => $query->period, 'chart' => ['labels' => [], 'points' => []],
        ];
        if (! $agent instanceof Agent) {
            return $empty;
        }

        /** @var array<string, mixed> $stats */
        $stats = $overview['stats'];

        $buckets = ReferralChartSeries::dayBuckets($today, $query->periodDays(), 10);
        $newPerDay = $this->center->referredMembers($agent)
            ->where('created_at', '>=', $buckets[0][0])
            ->selectRaw('DATE(created_at) AS bucket_day, COUNT(*) AS bucket_total')
            ->groupByRaw('DATE(created_at)')
            ->pluck('bucket_total', 'bucket_day')
            ->all();
        $growth = ReferralChartSeries::series($buckets, $newPerDay, cumulative: true, labelFormat: 'M d', scale: 0);

        return [
            'total' => (int) $stats['total_referrals'],
            'active' => (int) $stats['active_referrals'],
            'commission' => (string) $stats['lifetime_commission'],
            'clicks' => (int) $stats['total_clicks'],
            'signups' => ReferralLinkClick::query()
                ->where('agent_id', $agent->getKey())
                ->whereNotNull('converted_user_id')
                ->count(),
            'period' => $query->period,
            'chart' => ['labels' => $growth['labels'], 'points' => $growth['points']],
        ];
    }

    /**
     * Total = everything the agent earned (accrued + paid, reversals removed); Pending = earned but not yet paid
     * into the commission wallet; Paid out = credited to the wallet; Available = what the commission wallet holds
     * and can be withdrawn now. The payout button asks for the whole available balance, capped at the withdrawal
     * maximum, and is offered only from the withdrawal minimum up and only while withdrawals are open.
     *
     * @param  array<string, mixed>  $overview
     * @param  array<string, mixed>  $program
     * @return array<string, mixed>
     */
    private function commission(?Agent $agent, array $overview, array $program): array
    {
        $minimum = (string) $program['min_payout'];
        $block = [
            'rate' => '0.00', 'total' => '0.00', 'available' => '0.00', 'pending' => '0.00', 'paid' => '0.00',
            'payout_amount' => '0.00', 'payout_key' => null, 'can_request_payout' => false, 'recent' => [],
        ];
        if (! $agent instanceof Agent) {
            return $block;
        }

        /** @var array<string, mixed> $stats */
        $stats = $overview['stats'];
        $available = $this->decimal($stats['available_commission_balance']);
        $maximum = $this->decimal(config('finance.withdrawal.max'));
        $payoutAmount = bccomp($maximum, '0.00', 2) > 0 && bccomp($available, $maximum, 2) > 0 ? $maximum : $available;
        $canRequest = (bool) $program['withdrawals_open']
            && bccomp($available, '0.00', 2) > 0
            && bccomp($available, $minimum, 2) >= 0;

        return [
            'rate' => (string) $overview['commission_rate_percent'],
            'total' => (string) $stats['lifetime_commission'],
            'available' => $available,
            'pending' => (string) $stats['pending_commission'],
            'paid' => $this->decimal($agent->total_commission_paid),
            'payout_amount' => $payoutAmount,
            // One key per rendered page: pressing the button twice replays the same request instead of paying twice.
            'payout_key' => $canRequest ? (string) Str::uuid() : null,
            'can_request_payout' => $canRequest,
            'recent' => $this->recentCommissions($agent),
        ];
    }

    /**
     * The facts about the PROGRAM that page copy may state, independent of who is looking. Nothing here is typed into
     * a view: a value comes from the rule that enforces it, and a fact that is not configured is null / absent so the
     * copy that would have used it is left out.
     *
     *  - headline_rate      highest PUBLISHED commission band (AffiliateCommissionDisplayService), or null
     *  - min_payout         the withdrawal minimum the engine enforces (finance.withdrawal.min)
     *  - withdrawals_open   whether the engine can take a NEW request now (see withdrawalsOpen())
     *  - active_window_days the owner's definition of an active referral (ReferralCenterService::activeWindowDays())
     *  - commission_base    what the rate is applied to: `turnover` (bet stakes) or `net_revenue` (stake - payout),
     *                       exactly as CommissionCalculationService reads agent.commission.mode
     *  - support            the published support window {hours: "HH:MM–HH:MM", timezone: zone|null}, or null when none
     *                       is published
     *
     * @return array{
     *     headline_rate: string|null, min_payout: string, withdrawals_open: bool, active_window_days: int,
     *     commission_base: string, support: array{hours: string, timezone: string|null}|null
     * }
     */
    private function program(): array
    {
        return [
            'headline_rate' => $this->headlineRate(),
            'min_payout' => $this->decimal(config('finance.withdrawal.min')),
            'withdrawals_open' => $this->withdrawalsOpen(),
            'active_window_days' => $this->center->activeWindowDays(),
            'commission_base' => (string) config('agent.commission.mode', 'turnover') === 'net_revenue' ? 'net_revenue' : 'turnover',
            'support' => $this->support(),
        ];
    }

    /**
     * The support window the platform publishes (player_experience.support), e.g. 08:00–22:00 in Asia/Bangkok.
     * Anything that is not a plain HH:MM-HH:MM range is not published, so nothing is stated.
     *
     * @return array{hours: string, timezone: string|null}|null
     */
    private function support(): ?array
    {
        $hours = (string) config('player_experience.support.hours', '');
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $hours) !== 1) {
            return null;
        }

        $zone = (string) config('player_experience.support.timezone', '');

        return [
            'hours' => str_replace('-', '–', $hours),
            'timezone' => in_array($zone, timezone_identifiers_list(), true) ? $zone : null,
        ];
    }

    /**
     * Can the withdrawal engine take a NEW request right now? The two global switches it checks itself: the
     * payment.withdrawal.enabled flag (WithdrawalRequestWithHoldService) and the real-money gate (WithdrawalService,
     * which is closed unless the operator opened it with exactly `true`). Member-level rules (KYC, responsible
     * gaming, bank account, limits) stay with the engine and come back as the API's own refusal message.
     */
    private function withdrawalsOpen(): bool
    {
        return (bool) config('payment.withdrawal.enabled', false) && $this->realMoney->isOpen();
    }

    /**
     * The figure the center page may advertise as "earn up to X%": the highest PUBLISHED band (a band the operator
     * enabled AND marked public-visible, with publishing switched on). Null when nothing is published, so the page
     * then carries no number at all. It is never read from an agent's own rate, and never a literal.
     */
    private function headlineRate(): ?string
    {
        $best = null;
        foreach ($this->display->publicCatalogue()['bands'] as $band) {
            $rate = (string) $band['rate_percentage'];
            if (preg_match('/^\d+(\.\d+)?$/', $rate) !== 1) {
                continue;
            }
            $rate = bcadd($rate, '0.00', 2);
            if (bccomp($rate, '0.00', 2) > 0 && ($best === null || bccomp($rate, $best, 2) > 0)) {
                $best = $rate;
            }
        }

        return $best;
    }

    /**
     * @return array<string, mixed>
     */
    private function earnings(?Agent $agent, ReferralCenterPageQuery $query, DateTimeImmutable $today): array
    {
        $block = [
            'period' => $query->earningsPeriod, 'total' => '0.00', 'chart' => ['labels' => [], 'points' => []],
            'best' => ['amount' => '0.00', 'label' => '', 'unit' => 'day'], 'average' => ['amount' => '0.00', 'unit' => 'day'],
        ];
        if (! $agent instanceof Agent) {
            return $block;
        }

        $monthly = $query->earningsPeriod === '12m';
        $buckets = $monthly
            ? ReferralChartSeries::monthBuckets($today, $query->earningsSpan())
            : ReferralChartSeries::dayBuckets($today, $query->earningsSpan(), 30);
        $perDay = $this->center->earningsByDay($agent, Carbon::instance($buckets[0][0]));
        $series = ReferralChartSeries::series(
            $buckets,
            $perDay,
            cumulative: false,
            labelFormat: $monthly ? 'M Y' : 'M d',
            scale: 2,
            rangeLabels: ! $monthly,
        );

        // Best and average are computed here, exactly, for the unit the chart really uses: one day, a block of days
        // (the 90-day chart sums 3-day blocks), or a month. "Average per day" is the total over every day covered.
        $blockDays = (int) $buckets[0][0]->setTime(0, 0, 0)->diff($buckets[0][1]->setTime(0, 0, 0))->days + 1;
        $bestUnit = $monthly ? 'month' : ($blockDays === 1 ? 'day' : $blockDays.' days');
        $divisor = $monthly ? count($buckets) : max(1, $series['days']);

        return [
            'period' => $query->earningsPeriod,
            'total' => $series['total'],
            'chart' => ['labels' => $series['labels'], 'points' => $series['points']],
            'best' => ['amount' => $series['best']['amount'] ?? '0.00', 'label' => $series['best']['label'] ?? '', 'unit' => $bestUnit],
            'average' => ['amount' => $this->roundedShare($series['total'], $divisor), 'unit' => $monthly ? 'month' : 'day'],
        ];
    }

    /**
     * `$amount / $divisor` as a two-decimal string, rounded half up, in exact arithmetic.
     */
    private function roundedShare(string $amount, int $divisor): string
    {
        return bcadd(bcdiv($amount, (string) max(1, $divisor), 6), '0.005', 2);
    }

    /**
     * @return array<string, mixed>
     */
    private function users(User $member, ?Agent $agent, ReferralCenterPageQuery $query, CarbonInterface $now): array
    {
        $block = [
            'rows' => [], 'q' => $query->search,
            'pagination' => [
                'page' => 1, 'pages' => 1, 'total' => 0, 'per_page' => $query->perPage,
                'prev_url' => null, 'next_url' => null,
            ],
        ];
        if (! $agent instanceof Agent) {
            return $block;
        }

        $team = $this->center->teamFor($member, $query->perPage, $now, $query->search, $query->page);
        // A stale link can point past the last page: show the last page rather than an empty list.
        if ($team['items'] === [] && $team['pagination']['total'] > 0 && $query->page > $team['pagination']['last_page']) {
            $team = $this->center->teamFor($member, $query->perPage, $now, $query->search, $team['pagination']['last_page']);
        }

        $page = $team['pagination']['current_page'];
        $pages = $team['pagination']['last_page'];
        $url = $query->pageUrl;

        return [
            'rows' => array_map($this->row(...), $team['items']),
            'q' => $query->search,
            'pagination' => [
                'page' => $page,
                'pages' => $pages,
                'total' => $team['pagination']['total'],
                'per_page' => $team['pagination']['per_page'],
                'prev_url' => $page > 1 && $url !== null ? $url($page - 1) : null,
                'next_url' => $page < $pages && $url !== null ? $url($page + 1) : null,
            ],
        ];
    }

    /**
     * The newest referrals for the "Your Referral Team" card. Page 1 is pinned so a ?page= in the address bar
     * cannot move this card.
     *
     * @return list<array{username: string, joined: string, status: string, commission: string}>
     */
    private function team(User $member, ?Agent $agent, CarbonInterface $now): array
    {
        if (! $agent instanceof Agent) {
            return [];
        }

        $size = max(1, (int) config('referral_center.team_size', 5));

        return array_map($this->row(...), $this->center->teamFor($member, $size, $now, null, 1)['items']);
    }

    // ----------------------------------------------------------------- helpers

    /**
     * @return list<array{date: string, user: string, amount: string}>
     */
    private function recentCommissions(Agent $agent): array
    {
        $rows = $this->center->liveCommissions($agent)
            ->orderByDesc('accrued_at')
            ->orderByDesc('id')
            ->limit(max(1, (int) config('referral_center.recent_commissions', 6)))
            ->get(['id', 'user_id', 'commission_amount', 'accrued_at', 'created_at']);

        $names = User::withTrashed()
            ->whereIn('id', $rows->pluck('user_id')->filter()->all())
            ->pluck('username', 'id');

        $recent = [];
        foreach ($rows as $row) {
            $name = $row->user_id !== null ? (string) ($names[$row->user_id] ?? '') : '';
            $recent[] = [
                'date' => ($row->accrued_at ?? $row->created_at)?->format('M d, Y') ?? '',
                'user' => $name === '' ? '' : $this->center->maskUsername($name),
                'amount' => $this->decimal($row->commission_amount),
            ];
        }

        return $recent;
    }

    /**
     * One referral row as the pages draw it (username already masked by the owner).
     *
     * @param  array{masked_username: string, joined_at: string|null, is_active: bool, commission_generated: string}  $item
     * @return array{username: string, joined: string, status: string, commission: string}
     */
    private function row(array $item): array
    {
        return [
            'username' => $item['masked_username'],
            'joined' => $item['joined_at'] !== null ? Carbon::parse($item['joined_at'])->format('M d, Y') : '',
            'status' => $item['is_active'] ? 'active' : 'inactive',
            'commission' => $item['commission_generated'],
        ];
    }

    private function decimal(mixed $value): string
    {
        $text = is_string($value) ? trim($value) : (is_int($value) || is_float($value) ? (string) $value : '0');

        return preg_match('/^\d+(\.\d+)?$/', $text) === 1 ? bcadd($text, '0.00', 2) : '0.00';
    }

    private function payoutUrl(): ?string
    {
        $name = 'api.v1.me.referral-center.payout-requests.store';

        return Route::has($name) ? route($name, [], false) : null;
    }
}
