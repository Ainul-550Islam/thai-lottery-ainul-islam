<?php

declare(strict_types=1);

namespace App\Services\Home;

use App\Enums\BetStatus;
use App\Enums\Currency;
use App\Models\Bet;
use App\Models\User;
use App\Support\Analytics\BettingSeriesAggregator;
use DateTimeInterface;
use Generator;
use Illuminate\Support\Carbon;

/**
 * Time-series betting analytics for one member.
 *
 * GET /me/dashboard-summary gives lifetime and "right now" numbers; it has no
 * time axis, so an app cannot draw a trend from it. This reads the member's own
 * bets in a bounded date range and hands them to BettingSeriesAggregator.
 *
 * The bucketing is done in PHP on purpose. Date truncation SQL differs between
 * the engines this project runs on (the SQLite test lane and the production
 * database), and the money must be summed with BCMath string arithmetic, which
 * SQL SUM cannot give. A member's bets over at most 366 days are streamed with
 * a cursor over five selected columns, so memory stays flat.
 *
 * Read-only, member-scoped by user_id, single currency per call (amounts in
 * different currencies are never added together).
 */
final class PlayerBettingAnalyticsService
{
    public function __construct(
        private readonly BettingSeriesAggregator $aggregator,
    ) {}

    /**
     * @return array{currency: string, range: array<string, string>, totals: array<string, int|string>, series: list<array<string, int|string>>, generated_at: string}
     */
    public function forMember(
        User $member,
        DateTimeInterface $from,
        DateTimeInterface $to,
        string $interval,
        Currency $currency,
    ): array {
        $start = Carbon::instance($from)->startOfDay();
        $end = Carbon::instance($to)->endOfDay();

        $result = $this->aggregator->aggregate(
            $this->rows($member, $start, $end, $currency),
            $start,
            $end,
            $interval,
        );

        return [
            'currency' => $currency->value,
            'range' => [
                'from' => $start->toDateString(),
                'to' => $end->toDateString(),
                'interval' => $interval,
                'timezone' => $start->getTimezone()->getName(),
            ],
            'totals' => $result['totals'],
            'series' => $result['series'],
            'generated_at' => Carbon::now()->toIso8601String(),
        ];
    }

    /**
     * @return Generator<int, array{status: string, stake: string, payout: string, placed_at: DateTimeInterface}>
     */
    private function rows(User $member, DateTimeInterface $start, DateTimeInterface $end, Currency $currency): Generator
    {
        $bets = Bet::query()
            ->select(['id', 'status', 'stake_amount', 'actual_payout', 'placed_at'])
            ->where('user_id', $member->getKey())
            ->where('currency', $currency->value)
            ->whereBetween('placed_at', [$start, $end])
            ->orderBy('id')
            ->cursor();

        foreach ($bets as $bet) {
            $status = $bet->status;
            $payout = $bet->actual_payout;

            yield [
                'status' => $status instanceof BetStatus ? $status->value : (string) $status,
                'stake' => (string) $bet->stake_amount,
                'payout' => $payout === null ? '0.00' : (string) $payout,
                'placed_at' => $bet->placed_at,
            ];
        }
    }
}
