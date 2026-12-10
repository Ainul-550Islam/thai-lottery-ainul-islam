<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\CommissionStatus;
use App\Enums\DrawStatus;
use App\Models\Agent;
use App\Models\AgentCommission;
use App\Models\Draw;
use App\Models\User;
use App\Services\Agent\AgentCommissionPayoutService;
use App\Services\Compliance\RealMoneyGate;
use App\Services\Finance\WalletService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Settles agent commissions of SETTLED draws into the agents' commission wallets.
 *
 * Nothing else in the application calls AgentCommissionPayoutService::settle() (the shared draw/manual writer), so
 * without this command an accrued commission is never paid and the Referral Center's "Available Balance" stays at
 * zero. The writer is not touched by this command: every proof, lock and ledger rule stays inside it. This command
 * only decides WHEN to call it, and refuses unless every condition holds:
 *
 *   - the draw is Completed (config/agent.php: "payable only after the related draw is settled");
 *   - the hold has passed: agent.pending.hold_hours_before_payable hours after draws.completed_at;
 *   - agent.settlement.enabled is exactly true (hard-coded false in config/agent.php) and RealMoneyGate is open;
 *   - a named reviewer exists (agent.settlement.require_manual_approval is true) and --commit is given;
 *   - the writer credits the configured wallet type (02-missing-backend/patches/agent-commission-payout-commission-wallet.patch).
 *
 * The target wallet of each agent is created here, first, outside the writer's transaction, because the writer's
 * routing never creates a wallet late. Without --commit nothing is created or changed.
 *
 * Settlement is per draw on purpose: the writer's agent-wide mode pays every unpaid commission of an agent, including
 * those of draws that have not been settled yet. agent.commission.min_payable_amount is not applied (the engine has
 * no per-agent threshold). Nothing schedules this command.
 */
final class SettleAgentCommissionsCommand extends Command
{
    protected $signature = 'agents:settle-commissions
        {--draw= : Settle the commissions of this one settled (Completed) draw}
        {--all : Settle every settled draw that is past the hold and still has unpaid commissions}
        {--reviewer= : Id of the user who authorises this run (required with --commit)}
        {--commit : Settle for real; without it the command only reports what it would settle}';

    protected $description = 'Settle agent commissions of settled draws into the commission wallets (preview by default; needs agent.settlement.enabled and the real-money gate)';

    public function handle(AgentCommissionPayoutService $payouts, WalletService $wallets, RealMoneyGate $realMoney): int
    {
        $drawOption = $this->option('draw');
        $hasDraw = $drawOption !== null && $drawOption !== '';
        $all = (bool) $this->option('all');
        if ($hasDraw === $all) {
            $this->error('Give exactly one of --draw=<id> or --all.');

            return self::FAILURE;
        }

        $hold = max(0, (int) config('agent.pending.hold_hours_before_payable', 24));
        $cutoff = Carbon::now()->subHours($hold);
        $batch = max(1, (int) config('agent.settlement.batch_size', 100));
        $notUnpaid = [CommissionStatus::Paid->value, CommissionStatus::Cancelled->value, CommissionStatus::Reversed->value];

        $this->line('Rule: a commission is settled only after its draw is settled and '.$hold.'h have passed since draws.completed_at.');

        $draws = $this->eligibleDraws($hasDraw ? (int) $drawOption : null, $hold, $cutoff, $batch, $notUnpaid);
        if ($draws === null) {
            return self::FAILURE;
        }
        if (! $hasDraw && count($draws) === $batch) {
            $this->line('Batch limit reached ('.$batch.' draws): run again for the rest.');
        }

        $this->report($draws, $cutoff, $notUnpaid);

        $patched = method_exists($payouts, 'targetWalletType');
        $walletType = $this->targetWalletName($payouts, $patched);
        if (! $patched) {
            $this->warn('The commission writer is NOT patched: it would credit the user\'s lowest-id wallet, not the commission wallet. Apply 02-missing-backend/patches/agent-commission-payout-commission-wallet.patch before any real run.');
        }

        $drawIds = array_map(static fn (Draw $draw): int => (int) $draw->getKey(), $draws);
        $stray = $patched && $drawIds !== [] ? $this->paidIntoOtherWallets($drawIds, $walletType) : 0;
        if ($stray > 0) {
            $this->warn($stray.' commission(s) of these draws were already paid into a wallet that is not a '.$walletType.' wallet; the writer refuses to replay them. Resolve them first.');
        }

        if (! (bool) $this->option('commit')) {
            $this->info('Preview only: nothing was created or changed. Add --commit --reviewer=<user id> to settle (needs agent.settlement.enabled and the real-money gate).');

            return self::SUCCESS;
        }

        if (config('agent.settlement.enabled') !== true) {
            $this->error('Settlement is switched off (agent.settlement.enabled in config/agent.php). Nothing was changed.');

            return self::FAILURE;
        }
        if (! $realMoney->isOpen()) {
            $this->error('The real-money gate is closed. Nothing was changed.');

            return self::FAILURE;
        }

        $reviewerOption = $this->option('reviewer');
        $reviewer = $reviewerOption === null || $reviewerOption === '' ? null : User::query()->find((int) $reviewerOption);
        if (! $reviewer instanceof User) {
            $this->error('--reviewer=<id of an existing user> is required with --commit. Nothing was changed.');

            return self::FAILURE;
        }
        if (! $patched || $stray > 0) {
            $this->error('Refusing to settle until the points above are resolved. Nothing was changed.');

            return self::FAILURE;
        }
        if ($draws === []) {
            $this->info('No settled draw is ready: nothing to settle.');

            return self::SUCCESS;
        }

        return $this->settleAll($draws, $payouts, $wallets, $walletType, (int) $reviewer->getKey());
    }

    /**
     * The draws to settle. Null when an explicit --draw cannot be settled at all (the reason has been printed);
     * an empty list when it is only still inside the hold.
     *
     * @param  list<string>  $notUnpaid
     * @return list<Draw>|null
     */
    private function eligibleDraws(?int $drawId, int $hold, Carbon $cutoff, int $batch, array $notUnpaid): ?array
    {
        if ($drawId !== null) {
            $draw = Draw::query()->find($drawId);
            if (! $draw instanceof Draw) {
                $this->error('Draw #'.$drawId.' does not exist.');

                return null;
            }
            if ($draw->status !== DrawStatus::Completed) {
                $this->error('Draw #'.$drawId.' is not settled (status '.$draw->status->value.'): its commissions are not payable yet.');

                return null;
            }
            if ($draw->completed_at === null) {
                $this->error('Draw #'.$drawId.' has no completed_at, so the hold cannot be measured: nothing will be settled for it.');

                return null;
            }
            if ($draw->completed_at->gt($cutoff)) {
                $this->warn('Draw #'.$drawId.' is still inside the hold: it can be settled after '.$draw->completed_at->copy()->addHours($hold)->toDateTimeString().'.');

                return [];
            }

            return [$draw];
        }

        return Draw::query()
            ->where('status', DrawStatus::Completed->value)
            ->whereNotNull('completed_at')
            ->where('completed_at', '<=', $cutoff)
            ->whereIn('id', AgentCommission::query()->whereNotIn('status', $notUnpaid)->select('draw_id'))
            ->orderBy('id')
            ->limit($batch)
            ->get()
            ->all();
    }

    /**
     * @param  list<Draw>  $draws
     * @param  list<string>  $notUnpaid
     */
    private function report(array $draws, Carbon $cutoff, array $notUnpaid): void
    {
        $byId = [];
        foreach ($draws as $draw) {
            $byId[(int) $draw->getKey()] = $draw;
        }

        if ($byId !== []) {
            $rows = AgentCommission::query()
                ->whereIn('draw_id', array_keys($byId))
                ->whereNotIn('status', $notUnpaid)
                ->groupBy('draw_id')
                ->orderBy('draw_id')
                ->selectRaw('draw_id, COUNT(*) as unpaid_count, COALESCE(SUM(commission_amount), 0) as unpaid_total')
                ->get();
            $table = [];
            foreach ($rows as $row) {
                $completedAt = $byId[(int) $row->draw_id]->completed_at ?? null;
                $table[] = [(string) $row->draw_id, $completedAt === null ? '' : $completedAt->toDateTimeString(), (int) $row->unpaid_count, is_numeric($row->unpaid_total) ? bcadd((string) $row->unpaid_total, '0', 2) : '0.00'];
            }
            $this->table(['Draw', 'Completed at', 'Unpaid commissions', 'Unpaid total'], $table);
        } else {
            $this->line('No settled draw with unpaid commissions is ready (past the hold).');
        }

        $notSettled = AgentCommission::query()
            ->whereNotIn('status', $notUnpaid)
            ->whereIn('draw_id', Draw::query()->where('status', '!=', DrawStatus::Completed->value)->select('id'))
            ->selectRaw('COUNT(*) as row_count, COALESCE(SUM(commission_amount), 0) as row_total')
            ->first();
        $inHold = AgentCommission::query()
            ->whereNotIn('status', $notUnpaid)
            ->whereIn('draw_id', Draw::query()->where('status', DrawStatus::Completed->value)->where(static function ($query) use ($cutoff): void {
                $query->whereNull('completed_at')->orWhere('completed_at', '>', $cutoff);
            })->select('id'))
            ->selectRaw('COUNT(*) as row_count, COALESCE(SUM(commission_amount), 0) as row_total')
            ->first();

        $this->line('Not payable yet: '.(int) ($notSettled->row_count ?? 0).' commission(s) on draws that are not settled, '.(int) ($inHold->row_count ?? 0).' on settled draws still inside the hold or with no completed_at.');
    }

    private function targetWalletName(AgentCommissionPayoutService $payouts, bool $patched): string
    {
        if ($patched) {
            try {
                return $payouts->targetWalletType()->value;
            } catch (Throwable) {
                // An invalid agent.settlement.target_wallet_type: the writer will refuse; show the configured text.
            }
        }

        return (string) config('agent.settlement.target_wallet_type', 'commission');
    }

    /** @param  list<int>  $drawIds */
    private function paidIntoOtherWallets(array $drawIds, string $walletType): int
    {
        return DB::table('agent_commission_payouts as p')
            ->join('agent_commissions as c', 'c.id', '=', 'p.commission_id')
            ->join('wallets as w', 'w.id', '=', 'p.wallet_id')
            ->whereIn('c.draw_id', $drawIds)
            ->where('w.type', '!=', $walletType)
            ->count();
    }

    /** @param  list<Draw>  $draws */
    private function settleAll(array $draws, AgentCommissionPayoutService $payouts, WalletService $wallets, string $walletType, int $reviewerId): int
    {
        $failed = 0;
        $settled = 0;
        foreach ($draws as $draw) {
            $drawId = (int) $draw->getKey();
            try {
                $this->ensureWallets($drawId, $wallets, $payouts);
                $result = $payouts->settle(drawId: $drawId, reviewerId: $reviewerId);
                $settled += $result->commissionsSettled;
                $held = (int) ($result->context['held_commissions'] ?? 0);
                $this->line(sprintf(
                    'Draw #%d: settled %d commission(s), %s %s into %s wallets%s.',
                    $drawId,
                    $result->commissionsSettled,
                    $result->totalCommissionPaid,
                    $result->currency,
                    $walletType,
                    $held > 0 ? ', '.$held.' held (agent not active)' : '',
                ));
            } catch (Throwable $exception) {
                $failed++;
                report($exception);
                $this->error('Draw #'.$drawId.' failed: '.$exception->getMessage().' The writer settles a draw in one transaction, so none of it was partly paid.');
            }
        }

        $this->info('Settled '.$settled.' commission(s) across '.(count($draws) - $failed).' draw(s); '.$failed.' draw(s) failed.');

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** Creates, outside the writer's transaction, the target wallet of every agent with a commission in the draw. */
    private function ensureWallets(int $drawId, WalletService $wallets, AgentCommissionPayoutService $payouts): void
    {
        $type = $payouts->targetWalletType();
        $rows = AgentCommission::query()
            ->where('draw_id', $drawId)
            ->whereNotIn('status', [CommissionStatus::Cancelled->value, CommissionStatus::Reversed->value])
            ->get(['agent_id', 'currency']);
        if ($rows->isEmpty()) {
            return;
        }

        $owners = Agent::withTrashed()->whereIn('id', $rows->pluck('agent_id')->unique()->all())->pluck('user_id', 'id');
        $seen = [];
        foreach ($rows as $row) {
            $userId = $owners->get($row->agent_id);
            $key = $userId.'|'.(is_object($row->currency) ? $row->currency->value : (string) $row->currency);
            if ($userId === null || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $wallets->getOrCreateWallet((int) $userId, $row->currency, $type);
        }
    }
}
