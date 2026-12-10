<?php

use App\Jobs\Betting\ExpireBetCancellationRequestsJob;
use App\Jobs\CalculatePrizeTaxJob;
use App\Jobs\CloseExpiredClaimWindowsJob;
use App\Jobs\DeliverDueRealityChecksJob;
use App\Jobs\DispatchPendingNotificationsJob;
use App\Jobs\EnforceResponsibleGamingLimitsJob;
use App\Jobs\ExpireMfaChallengesJob;
use App\Jobs\ExpireReportExportsJob;
use App\Jobs\ExpireSelfExclusionsJob;
use App\Jobs\ExpireStaleNotificationsJob;
use App\Jobs\ExpireStalePaymentIntentsJob;
use App\Jobs\ExpireUnclaimedPrizesJob;
use App\Jobs\ExpireWalletReservationsJob;
use App\Jobs\GeneratePayoutBatchJob;
use App\Jobs\GeneratePayoutStatementJob;
use App\Jobs\LotteryGames\GenerateGameDrawsJob;
use App\Jobs\LotteryGames\ImportGameResultsJob;
use App\Jobs\ReassessAmlRiskJob;
use App\Jobs\ReconcilePaymentProviderJob;
use App\Jobs\ReconcileWalletLedgersJob;
use App\Jobs\ReleaseExpiredTicketReservationsJob;
use App\Jobs\RetryFailedNotificationsJob;
use App\Jobs\ReviewFinancialHoldsJob;
use App\Jobs\ReviewHighRiskSecurityEventsJob;
use App\Jobs\ReviewOpenComplianceCasesJob;
use App\Jobs\ReviewPlayerProtectionCasesJob;
use App\Jobs\RevokeExpiredSessionsJob;
use App\Jobs\SweepUnclaimedPrizesJob;
use App\Jobs\VerifyPendingKycDocumentsJob;
use App\Jobs\VerifyRetailTicketInventoryJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled lanes
|--------------------------------------------------------------------------
|
| Every recurring batch job the lane trees manufacture. Each job already
| carries its own concurrency guard (ShouldBeUnique keyed on the cadence),
| so the scheduler's cadence and the job's unique window are built to
| agree — never twice in the same window, never skipped silently.
|
| Money-critical lanes get names so `schedule:work` output and ops
| monitoring each call them by their business identity.
|
*/

// Core draw cadence is registered in bootstrap/app.php; periodic guard audit is scheduled here.
Schedule::command('settlement:verify-guards')->everySixHours()->withoutOverlapping()->onOneServer();

// Real-money prize settlement for published draws (added).
//
// Until this task existed the only trigger for paying winners was an operator typing
// `php artisan lottery:settle-draw-chunked --draw=ID`; the unattended lottery:tick settles only as
// the non-monetary simulation, which production refuses. The task is registered ONLY when the
// operator opted in (LOTTERY_AUTO_PAYOUT) and the automation kill switch is on - not registered
// and returning early, but not registered at all, exactly like lottery:tick in bootstrap/app.php.
// The command re-checks every switch itself and refuses unless PRIZE_PAYOUT_SAFETY_MODE=LIVE.
// withoutOverlapping() keeps two instances from driving the same run; the run row is the
// serialization point if one ever does.
if ((bool) config('lottery.automation.enabled', false) === true
    && (bool) config('lottery.payouts.auto_process', false) === true) {
    Schedule::command('lottery:settle-published-draws')
        ->everyMinute()
        ->name('lottery-settle-published-draws')
        ->withoutOverlapping(120)
        ->runInBackground()
        ->onOneServer()
        ->timezone((string) config('lottery.timezone', 'UTC'))
        ->appendOutputTo(storage_path('logs/lottery-settle-published.log'))
        ->description('Pay the prizes of published draws once the payout delay has elapsed');
}

// Per-draw totals on the admin Draws page (added). draws.total_bets / total_amount_wagered / total_payout /
// house_profit are documented as cached aggregates but nothing wrote them, so a live draw showed zeros.
// This recomputes them from the bets (read-only for money, writes only those four cached columns).
// Registered whenever the automation kill switch is on, like lottery:tick.
if ((bool) config('lottery.automation.enabled', false) === true) {
    Schedule::command('lottery:refresh-draw-totals')
        ->everyFiveMinutes()
        ->name('lottery-refresh-draw-totals')
        ->withoutOverlapping(30)
        ->onOneServer()
        ->description('Refresh the cached per-draw bet, stake, payout and house-profit totals');
}

// Scheduler liveness: ops:health reads the timestamp this writes (HeartbeatCommand).
// No onOneServer()/withoutOverlapping() on purpose: both lock through the cache store,
// and a heartbeat that needs Redis cannot tell "scheduler dead" from "Redis down".
Schedule::command('ops:heartbeat')->everyMinute()->name('ops-heartbeat');
Schedule::command('stripe-followups:sweep')
    ->everyMinute()
    ->name('stripe-followup-routing-sweep')
    ->when(static fn (): bool => (bool) config('payment.deposit_followup_sweep.stripe.enabled', false))
    ->withoutOverlapping()
    ->onOneServer();

// Batch generation: fans approved-and-pending payouts into executor
// batches. The job's uniqueness window is per minute — cadence matches it.
Schedule::job(new GeneratePayoutBatchJob)
    ->everyMinute()
    ->name('payout-batch-generation')
    ->withoutOverlapping()
    ->onOneServer();

// Tax computation: approved prizes still waiting for arithmetic.
// Uniqueness: per hour, matching the hourly cadence.
Schedule::job(new CalculatePrizeTaxJob)
    ->hourlyAt(15)
    ->name('prize-tax-computation')
    ->withoutOverlapping()
    ->onOneServer();

// Statement paper: completed payouts whose documents do not exist yet.
Schedule::job(new GeneratePayoutStatementJob)
    ->hourlyAt(40)
    ->name('payout-statement-generation')
    ->withoutOverlapping()
    ->onOneServer();

// Daily 03:xx ladder: expiry → window close → disposal sweep. Order
// matters and is preserved by the clock offsets: claims lapse first,
// then windows close, then lapsed prizes enroll into disposal.
Schedule::job(new ExpireUnclaimedPrizesJob)
    ->dailyAt('03:10')
    ->name('unclaimed-prize-expiry')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new CloseExpiredClaimWindowsJob)
    ->dailyAt('03:20')
    ->name('claim-window-closure')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new SweepUnclaimedPrizesJob)
    ->dailyAt('03:30')
    ->name('unclaimed-prize-disposal')
    ->withoutOverlapping()
    ->onOneServer();

// Retail inventory lanes (batch-8): stale reservations release on the
// quarter clock (they are time-bound reality, not a status), while the
// reconciler sweeps membership-invariant drift hourly, well inside any
// operating window.
Schedule::job(new ReleaseExpiredTicketReservationsJob)
    ->everyFifteenMinutes()
    ->name('retail-reservation-release')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new VerifyRetailTicketInventoryJob)
    ->hourlyAt(10)
    ->name('retail-inventory-reconciliation')
    ->withoutOverlapping()
    ->onOneServer();

// Wallet-liability reconciliation ladder (batch-11): the reservation
// minesweep fires often (reservation horizons are short and time-bound
// reality, not a status); holds are swept within their horizon window;
// the full wallet-liability reconciler walks the pockets hourly, well
// inside any operating window. Each cadence agrees with the jobs'
// own on-queue identity.
Schedule::job(new ExpireWalletReservationsJob)
    ->everyTenMinutes()
    ->name('wallet-reservation-expiry')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new ReviewFinancialHoldsJob)
    ->everyThirtyMinutes()
    ->name('financial-hold-review')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new ReconcileWalletLedgersJob)
    ->hourlyAt(5)
    ->name('wallet-liability-reconciliation')
    ->withoutOverlapping()
    ->onOneServer();

// Payment-provider integrity ladder (batch-12): stale intents collapse
// only when NOTHING on the provider's side says the money happened;
// provider-vs-internal reconciliation walks the payments paper hourly.
Schedule::job(new ExpireStalePaymentIntentsJob)
    ->everyFifteenMinutes()
    ->name('payment-intent-expiry')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new ReconcilePaymentProviderJob)
    ->hourlyAt(25)
    ->name('payment-provider-reconciliation')
    ->withoutOverlapping()
    ->onOneServer();

// Compliance integrity ladder (batch-13): documents lapse by physics,
// AML reassessment walks the users, the desk's own clock escalates
// stale files by the deterministic rule — each lane evidence-first.
Schedule::job(new VerifyPendingKycDocumentsJob)
    ->everyFifteenMinutes()
    ->name('kyc-document-engine')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new ReassessAmlRiskJob)
    ->hourlyAt(45)
    ->name('aml-risk-reassessment')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new ReviewOpenComplianceCasesJob)
    ->hourlyAt(55)
    ->name('compliance-desk-clock')
    ->withoutOverlapping()
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Zero-dispatch closure: recurring operational lanes
|--------------------------------------------------------------------------
|
| BLOCKER CLOSURE. Each job below existed, was fully implemented and was
| covered by unit tests, but had no producer anywhere in the application --
| nothing ever put it on a queue. In production that means notifications are
| written and never sent, expired sessions are never revoked, self-exclusions
| never lapse, and responsible-gaming limits are never enforced. The jobs
| looked healthy in code review and in the test suite precisely because the
| tests invoked handle() directly.
|
| These are all parameterless maintenance lanes, so the correct producer is
| the scheduler. Cadences are set from the business meaning of each lane, not
| from convenience. Every entry gets withoutOverlapping() because a slow run
| must never be re-entered, and onOneServer() because the deployment target is
| horizontally scaled.
|
*/

// ── Player protection ────────────────────────────────────────────────────
// A self-exclusion that does not lapse on time is a regulatory breach in both
// directions: too early re-admits an excluded player, too late holds someone
// out past their own chosen term.
Schedule::job(new ExpireSelfExclusionsJob)
    ->everyFiveMinutes()
    ->name('player-protection-self-exclusion-expiry')
    ->withoutOverlapping()
    ->onOneServer();

// Deposit/loss/session limits are only a control if something checks them.
Schedule::job(new EnforceResponsibleGamingLimitsJob)
    ->everyFiveMinutes()
    ->name('player-protection-limit-enforcement')
    ->withoutOverlapping()
    ->onOneServer();

// Reality checks are time-boxed prompts; late delivery defeats the purpose.
Schedule::job(new DeliverDueRealityChecksJob)
    ->everyMinute()
    ->name('player-protection-reality-checks')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new ReviewPlayerProtectionCasesJob)
    ->hourlyAt(25)
    ->name('player-protection-case-review')
    ->withoutOverlapping()
    ->onOneServer();

// ── Notification delivery ────────────────────────────────────────────────
// The outbox pattern only works when the drain runs. Without this the
// notifications table grows forever and no player is ever told anything.
Schedule::job(new DispatchPendingNotificationsJob)
    ->everyMinute()
    ->name('notification-outbox-drain')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new RetryFailedNotificationsJob)
    ->everyTenMinutes()
    ->name('notification-retry-sweep')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new ExpireStaleNotificationsJob)
    ->dailyAt('03:20')
    ->name('notification-retention-sweep')
    ->withoutOverlapping()
    ->onOneServer();

// ── Session, MFA and credential hygiene ──────────────────────────────────
// Sessions that outlive their expiry are an authentication defect, not a
// cleanup nicety.
Schedule::job(new RevokeExpiredSessionsJob)
    ->everyFiveMinutes()
    ->name('security-session-revocation')
    ->withoutOverlapping()
    ->onOneServer();

// An MFA challenge that never expires is a replayable second factor.
Schedule::job(new ExpireMfaChallengesJob)
    ->everyMinute()
    ->name('security-mfa-challenge-expiry')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::job(new ReviewHighRiskSecurityEventsJob)
    ->everyFifteenMinutes()
    ->name('security-high-risk-review')
    ->withoutOverlapping()
    ->onOneServer();

// ── Betting and reporting lifecycle ──────────────────────────────────────
// A cancellation request left open past its window silently keeps a player's
// stake in limbo.
Schedule::job(new ExpireBetCancellationRequestsJob)
    ->everyFiveMinutes()
    ->name('betting-cancellation-window-expiry')
    ->withoutOverlapping()
    ->onOneServer();

// Exports hold personal data; the retention clock has to actually tick.
Schedule::job(new ExpireReportExportsJob)
    ->hourlyAt(40)
    ->name('reporting-export-retention')
    ->withoutOverlapping()
    ->onOneServer();

// ── Privacy requests (BATCH 4) ───────────────────────────────────────────
// The retention clock has to actually tick: an expired personal-data archive
// that nobody deletes is a copy of somebody's records living past the day it
// was promised to disappear. The command refuses to run any sweep at all while
// the lane is off, so scheduling it here costs nothing on a deployment that has
// not turned the lane on.
Schedule::command('privacy:purge-expired')
    ->dailyAt('03:10')
    ->name('privacy-retention-purge')
    ->withoutOverlapping()
    ->onOneServer();

// The daily compliance digest. The job itself decides whether anything is due
// and is unique per day, so a re-run of the scheduler cannot send twice.
Schedule::command('privacy:sla-check')
    ->dailyAt('08:00')
    ->name('privacy-sla-check')
    ->withoutOverlapping()
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| GLO official result fetch
|--------------------------------------------------------------------------
| Runs every fifteen minutes through the draw window. The command itself
| refuses to run when the lane is not on the official source (production), when
| no endpoint is configured, or while the per-source circuit breaker is open, so
| a scheduler entry on a deployment that has not enabled the lane costs one
| config read and exits. It never publishes: ingestion stages a draft that a
| second person must confirm.
*/
Schedule::command('glo:fetch-official')
    ->everyFifteenMinutes()
    ->name('glo-official-result-fetch')
    ->withoutOverlapping()
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Batch 2 — digit-game lanes
|--------------------------------------------------------------------------
|
| generate-draws runs once a day (draws are materialised ahead, so a missed run
| is not a missed draw), and import-results polls every minute because a result
| that arrives is worth having within the minute.
|
| BOTH ARE GATED ON THE FRAMEWORK MASTER SWITCH. With
| config('lottery_games.master_enabled') false — the default — neither job is
| registered at all, rather than registered-and-returning-early: a task that
| exists but does nothing is indistinguishable in `schedule:list` from one that
| is meant to be working, and that ambiguity is how an unconfigured lane looks
| healthy for a week.
|
*/
if ((bool) config('lottery_games.master_enabled', false) === true) {
    Schedule::job(new GenerateGameDrawsJob(null, 7))
        ->dailyAt('00:10')
        ->name('lottery-games-generate-draws')
        ->withoutOverlapping()
        ->onOneServer();

    Schedule::job(new ImportGameResultsJob(null))
        ->everyMinute()
        ->name('lottery-games-import-results')
        ->withoutOverlapping()
        ->onOneServer();
}

/*
|--------------------------------------------------------------------------
| BATCH 3 — PLAYER EXPERIENCE (additive schedule entries)
|--------------------------------------------------------------------------
|
| Three entries (ops:heartbeat is scheduled near the top of this file), all idempotent, all safe to run more than once, all registered
| here rather than in bootstrap/app.php because this file is already the place a
| reader looks to answer "what runs and when". Adding them to the second
| schedule source would deepen a duplication this repository already has.
|
| WHY THE HEARTBEAT IS EVERY MINUTE
| /health/ready reports NOT_READY when the heartbeat is older than
| config('player_experience.health.scheduler_stale_seconds'). A per-minute stamp
| against a three-minute staleness window means a single missed tick is not an
| outage alarm, but three consecutive misses are — which is the right sensitivity
| for a cron that is supposed to run constantly.
|
*/

// One balance snapshot per wallet per day, after the day's money has settled.
// Idempotent by unique key, so a retry or a manual run is harmless.
Schedule::command('wallet:snapshot-balances')
    ->dailyAt('00:35')
    ->name('wallet-snapshot-balances')
    ->withoutOverlapping()
    ->onOneServer();

// Read-only ledger-vs-wallet sweep. Exit code 1 on a discrepancy, which is what an
// alerting wrapper reads. It NEVER corrects anything: see
// docs/ops/RUNBOOK_ledger_mismatch.md.
Schedule::command('ledger:verify')
    ->dailyAt('03:10')
    ->name('ledger-verify')
    ->withoutOverlapping()
    ->onOneServer();

// Draft slips whose clock ran out. Keeps the status column agreeing with reality
// for members who never came back to their basket.
Schedule::command('bet-slips:expire')
    ->hourly()
    ->name('bet-slip-expiry')
    ->withoutOverlapping()
    ->onOneServer();

