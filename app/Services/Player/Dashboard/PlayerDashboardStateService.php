<?php

declare(strict_types=1);

namespace App\Services\Player\Dashboard;

use App\Enums\BetStatus;
use App\Enums\Currency;
use App\Enums\DrawStatus;
use App\Models\Bet;
use App\Models\Draw;
use App\Models\FinancialTransaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Finance\Money;

/**
 * The player dashboard state, built once for both consumers:
 *   - the page (PlayerWebController::dashboard renders it inline as $state), and
 *   - the refresh endpoint api.v1.player.dashboard (PlayerDashboardStateController).
 *
 * The body of build() is the logic that used to live inside PlayerWebController::dashboard(), moved
 * unchanged (only the authenticated user is now a parameter), so the page and the endpoint can never
 * disagree about a number. Read-only: it writes nothing.
 */
final class PlayerDashboardStateService
{
    /**
     * @return array{state: array<string, mixed>, bettingClosesAt: mixed}
     */
    public function build(User $user): array
    {
        /** @var User $user */
        $wallet = Wallet::query()->where('user_id', $user->id)->first();
        $currency = $wallet?->currency instanceof Currency ? $wallet->currency : null;

        $openDraw = Draw::query()->where('status', DrawStatus::Open)->first();

        $upcomingDraws = Draw::query()
            ->whereIn('status', [DrawStatus::Open, DrawStatus::Scheduled])
            ->where('scheduled_at', '>=', now())
            ->orderBy('scheduled_at')
            ->take(4)
            ->get();

        $liveDraw = $openDraw ?? $upcomingDraws->first();

        $latest = Draw::query()
            ->whereIn('status', [DrawStatus::ResultPublished, DrawStatus::Completed])
            ->with('result')
            ->latest('completed_at')
            ->first();

        $recentBets = Bet::query()->where('user_id', $user->id)->latest('id')->take(5)->get();
        $recentTx = FinancialTransaction::query()->where('user_id', $user->id)->latest('id')->take(10)->get();

        $name = (string) ($user->name ?? $user->username ?? '');

        // Activity feed: bets plus deposits/wins found in the transaction log.
        $activity = [];
        foreach ($recentBets as $bet) {
            $activity[] = ['at' => $bet->created_at, 'type' => 'bet', 'text' => 'Bet Placed', 'ref' => '#'.$bet->bet_number];
        }
        foreach ($recentTx as $tx) {
            $t = strtolower($tx->type instanceof \BackedEnum ? (string) $tx->type->value : (string) $tx->type);
            $kind = str_contains($t, 'deposit') ? 'deposit' : (str_contains($t, 'win') || str_contains($t, 'payout') ? 'win' : null);
            $c = $tx->currency instanceof Currency ? $tx->currency : Currency::tryFrom((string) $tx->currency);
            if ($kind === null || $c === null) {
                continue;
            }
            $activity[] = [
                'at' => $tx->created_at,
                'type' => $kind,
                'text' => $kind === 'deposit' ? 'Deposit Successful' : 'Win Credited',
                'ref' => Money::fromDatabase((string) $tx->amount, $c)->format(),
            ];
        }
        usort($activity, fn ($a, $b) => $b['at'] <=> $a['at']);
        $activity = array_map(
            fn ($a) => ['type' => $a['type'], 'text' => $a['text'], 'ref' => $a['ref'], 'ago' => $a['at']?->diffForHumans() ?? ''],
            array_slice($activity, 0, 5),
        );

        $state = [
            'user' => ['name' => $name, 'initials' => mb_strtoupper(mb_substr($name, 0, 1)), 'tier' => null, 'notifications' => 0],
            'stats' => [
                'balance' => $currency ? Money::of((string) $wallet->balance, $currency)->format() : null,
                'balanceDelta' => null,
                'winnings' => $currency ? $this->sumWonPayouts($user->id, $currency) : null,
                'winningsDelta' => null,
                'bets' => Bet::query()->where('user_id', $user->id)->count(),
                'betsDelta' => null,
                'points' => null,   // no rewards system in the database yet
                'pointsDelta' => null,
            ],
            'live' => $liveDraw ? [
                'game' => 'Thai',
                'name' => 'Lottery',
                'drawNo' => (string) $liveDraw->draw_number,
                'drawAt' => $liveDraw->scheduled_at->toIso8601String(),
            ] : null,
            'results' => ($latest && $latest->result && $latest->result->first_prize) ? [[
                'label' => 'Thai Lottery',
                'drawNo' => (string) $latest->draw_number,
                'date' => $latest->completed_at?->format('D, M d, Y') ?? '',
                'balls' => str_split((string) $latest->result->first_prize),
                'nextDraw' => $upcomingDraws->first()?->scheduled_at?->format('H:i') ?? '—',
            ]] : [],
            'upcoming' => $upcomingDraws->values()->map(fn ($d, $i) => [
                'name' => (string) $d->draw_number,
                'time' => $d->scheduled_at->format('H:i'),
                'at' => $d->scheduled_at->toIso8601String(),
                'tone' => ['green', 'blue', 'purple', 'gold'][$i % 4],
            ])->all(),
            'activity' => $activity,
            'level' => ['tier' => null, 'pct' => null, 'next' => null], // no VIP levels in the database yet
        ];

        return [
            'state' => $state,
            // The countdown target is the OPEN draw's betting close; null when no draw is open.
            'bettingClosesAt' => $openDraw?->betting_close_at,
        ];
    }

    /** Sum potential_payout of this user's won bets through Money (no float math). */
    private function sumWonPayouts(int $userId, Currency $currency): string
    {
        $won = BetStatus::tryFrom('won');
        $total = Money::zero($currency);
        if ($won !== null) {
            $amounts = Bet::query()
                ->where('user_id', $userId)
                ->where('status', $won)
                ->where('currency', $currency->value)
                ->pluck('potential_payout');
            foreach ($amounts as $amount) {
                $total = $total->plus(Money::fromDatabase((string) $amount, $currency));
            }
        }

        return $total->format();
    }
}
