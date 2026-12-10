<?php

declare(strict_types=1);

namespace App\Console\Commands\Lottery;

use App\Enums\DrawStatus;
use App\Models\Draw;
use App\Models\SettlementRun;
use App\Services\Draw\ChunkedSettlementOrchestrator;
use App\Services\Draw\RealPrizeSettlementService;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Pays the prizes of published draws, unattended, once the payout delay has elapsed.
 *
 * ============================================================================
 * WHAT THIS CLOSES
 * ============================================================================
 * A player who wins on a published result is paid by the chunked real-money settlement
 * (ChunkedSettlementOrchestrator -> RealPrizeSettlementService::payWinningBet). Until
 * this command existed that path had exactly one trigger: an operator typing
 * `php artisan lottery:settle-draw-chunked --draw=ID`. The unattended `lottery:tick`
 * settles only as the NON-MONETARY simulation, which is refused in production, so in
 * production a published draw simply stayed `result_published` and nobody was paid until
 * somebody remembered to run the command by hand.
 *
 * `lottery.payouts.auto_process` (LOTTERY_AUTO_PAYOUT) and
 * `lottery.payouts.processing_delay_minutes` (LOTTERY_PAYOUT_DELAY_MINUTES) were declared
 * for exactly this and nothing read them except the boot-time safety check. This command
 * reads them.
 *
 * ============================================================================
 * IT MOVES NO MONEY ITSELF
 * ============================================================================
 * It selects draws and calls the SAME orchestrator the operator command uses
 * (`ChunkedSettlementOrchestrator::run()`): same deterministic per-(draw, bet) payout
 * reference, same per-bet wallet idempotency key, same four-eyes approval threshold, same
 * cursor and fingerprints. It is not a second settlement implementation and it cannot drift
 * from the first. A draw that is run twice, by this command and by an operator, is paid once.
 *
 * ============================================================================
 * WHEN IT RUNS (EVERY ONE OF THESE MUST HOLD)
 * ============================================================================
 *  1. lottery.automation.enabled is true (the maintenance kill switch the other automation
 *     commands share; --force bypasses ONLY this one).
 *  2. lottery.payouts.auto_process is true (LOTTERY_AUTO_PAYOUT) - the operator opted in.
 *  3. finance.prize_payout.safety_mode is exactly LIVE. In any other mode the orchestrator
 *     records payout obligations WITHOUT crediting a wallet and still finishes the run, and a
 *     finished run moves the draw to its terminal state. Unattended, that would close a draw
 *     with its winners unpaid, so a non-LIVE mode with auto_process on is refused, not run.
 *     (ProductionSafetyServiceProvider already treats that combination as a violation.)
 *  4. lottery.automation.auto_settle is false, except in production. That switch drives the
 *     non-monetary simulation, which would otherwise be free to mark a published draw terminal
 *     - without paying anybody - before this command reaches it. In production the simulation
 *     refuses by itself, so the switch cannot compete there.
 *
 * ============================================================================
 * WHICH DRAWS
 * ============================================================================
 * Status result_published, with a KNOWN publication time at least
 * lottery.payouts.processing_delay_minutes in the past. The delay is the operator's window to
 * notice a mistyped result, because a settled draw is terminal. A draw whose publication time is
 * unknown is left for an operator rather than paid on a guess.
 *
 * ============================================================================
 * WHAT IT DOES WITH A RUN THAT ALREADY EXISTS
 * ============================================================================
 *  - none            -> open one and settle it, chunk after chunk, then finalize.
 *  - open, recent    -> somebody (another process, a queue worker) is on it: left alone.
 *  - open, stale     -> the process that owned it died: resumed from its recorded cursor. Safe,
 *                       because every chunk is idempotent and the run row is the serialization
 *                       point.
 *  - aborted         -> NOT reopened. An aborted run is a person's decision to stop; it is
 *                       reported as a failure (non-zero exit) with the exact command to resume.
 *  - completed       -> nothing to do (reported as a failure only if the draw is somehow still
 *                       result_published, because that disagreement needs a person).
 *
 * Exit codes: 0 when nothing failed (including "switch is off"), 1 when a draw could not be
 * settled or the switches contradict each other.
 */
final class SettlePublishedDrawsCommand extends LotteryAutomationCommand
{
    /**
     * An open run that has not recorded a chunk for this long is treated as abandoned by the
     * process that opened it. A chunk is a few hundred bets in one transaction; five minutes
     * without one is not "slow", it is "gone".
     */
    private const STALE_RUN_MINUTES = 5;

    protected $signature = 'lottery:settle-published-draws
        {--dry-run : List the draws that would be settled without writing anything}
        {--force : Run even when lottery.automation.enabled is false (the payout switches are never bypassed)}';

    protected $description = 'Pay the prizes of published draws once the payout delay has elapsed (real money; requires LOTTERY_AUTO_PAYOUT and PRIZE_PAYOUT_SAFETY_MODE=LIVE)';

    protected function activity(): string
    {
        return 'settle for real money';
    }

    public function handle(): int
    {
        if (! $this->assertAutomationAllowed() || ! $this->assertNotInTransaction()) {
            return self::SUCCESS;
        }

        if ((bool) config('lottery.payouts.auto_process', false) !== true) {
            $this->warn('config(lottery.payouts.auto_process) is false (LOTTERY_AUTO_PAYOUT). Nothing was done. Settle a draw by hand with: php artisan lottery:settle-draw-chunked --draw=ID');

            return self::SUCCESS;
        }

        $safetyMode = app(RealPrizeSettlementService::class)->safetyMode();

        if ($safetyMode !== RealPrizeSettlementService::SAFETY_LIVE) {
            $this->error(sprintf(
                'Refusing: lottery.payouts.auto_process is on but finance.prize_payout.safety_mode is %s. In that mode a run records payout obligations WITHOUT crediting any wallet and still closes the draw, so winners would be left unpaid. Set PRIZE_PAYOUT_SAFETY_MODE=LIVE, or switch LOTTERY_AUTO_PAYOUT off.',
                $safetyMode,
            ));

            return self::FAILURE;
        }

        if ((bool) config('lottery.automation.auto_settle', false) === true && ! app()->environment('production')) {
            $this->error('Refusing: lottery.automation.auto_settle (LOTTERY_AUTO_SETTLE) is true outside production. The non-monetary simulation could mark a published draw terminal without paying anybody before this command reaches it. Set LOTTERY_AUTO_SETTLE=false wherever real payouts are enabled.');

            return self::FAILURE;
        }

        $orchestrator = app(ChunkedSettlementOrchestrator::class);

        $this->eachDueDraw(
            $this->duePayouts(),
            fn (Draw $draw): string => $this->settleOne($orchestrator, $draw),
        );

        return $this->exitCode();
    }

    /**
     * Published draws whose payout delay has elapsed.
     *
     * Same shape as DrawScheduleService::dueToSettle(), with two deliberate differences: the delay
     * is the PAYOUT delay (lottery.payouts.processing_delay_minutes), and a draw with no recorded
     * publication time is excluded instead of treated as due.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Draw>
     */
    private function duePayouts(?Carbon $now = null): \Illuminate\Database\Eloquent\Builder
    {
        $delay = max(0, (int) config('lottery.payouts.processing_delay_minutes', 15));
        $cutoff = ($now ?? Carbon::now())->copy()->subMinutes($delay);

        return Draw::query()
            ->where('status', DrawStatus::ResultPublished)
            ->whereNotNull('result_published_at')
            ->where('result_published_at', '<=', $cutoff)
            ->orderBy('scheduled_at');
    }

    private function settleOne(ChunkedSettlementOrchestrator $orchestrator, Draw $draw): string
    {
        $drawId = (int) $draw->getKey();
        $existing = $orchestrator->runFor($drawId);

        if ($existing instanceof SettlementRun) {
            if ($existing->isComplete()) {
                throw new RuntimeException(sprintf(
                    'Settlement run %d for draw %d is complete but the draw is still result_published. This disagreement needs a person: php artisan lottery:settle-draw-chunked --draw=%d --status',
                    (int) $existing->getKey(),
                    $drawId,
                    $drawId,
                ));
            }

            if ((string) $existing->status === SettlementRun::STATUS_ABORTED) {
                throw new RuntimeException(sprintf(
                    'Settlement run %d for draw %d is aborted%s. It is not reopened automatically. Look at it, then resume deliberately: php artisan lottery:settle-draw-chunked --draw=%d --resume',
                    (int) $existing->getKey(),
                    $drawId,
                    is_string($existing->failure_reason) && $existing->failure_reason !== '' ? ' ('.$existing->failure_reason.')' : '',
                    $drawId,
                ));
            }

            $lastActivity = $existing->last_chunk_at ?? $existing->started_at;

            if ($lastActivity !== null && $lastActivity->gt(Carbon::now()->subMinutes(self::STALE_RUN_MINUTES))) {
                return sprintf(
                    'a settlement run (id %d) is already in flight (last activity %s); left alone',
                    (int) $existing->getKey(),
                    $lastActivity->toIso8601String(),
                );
            }

            $this->warn(sprintf(
                '  run %d for draw %d has recorded nothing since %s; resuming it from its cursor.',
                (int) $existing->getKey(),
                $drawId,
                $lastActivity?->toIso8601String() ?? 'it opened',
            ));
        }

        $run = $orchestrator->run($drawId, null, $this->actorId());

        if (! $run->isComplete()) {
            throw new RuntimeException(sprintf(
                'Settlement run %d for draw %d did not complete; it is resumable from its recorded cursor.',
                (int) $run->getKey(),
                $drawId,
            ));
        }

        return sprintf(
            'settled: %d bet(s), %d winning selection(s), %d payout(s), prize total %s %s',
            (int) $run->bets_settled,
            (int) $run->winning_selections,
            (int) $run->payouts_created,
            (string) $run->total_prize,
            (string) ($run->currency ?? ''),
        );
    }

    /**
     * The operator the environment names, if any. started_by is nullable and this is best-effort:
     * not being able to name one is not a reason to leave a published draw unpaid.
     */
    private function actorId(): ?int
    {
        $id = config('lottery.settlement.actor_user_id');

        return is_numeric($id) ? (int) $id : null;
    }
}
