<?php

declare(strict_types=1);

namespace App\Console\Commands\Lottery;

use App\Enums\DrawStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps the cached per-draw totals on the admin Draws page true.
 *
 * ============================================================================
 * WHAT THIS CLOSES
 * ============================================================================
 * draws.total_bets, total_amount_wagered, total_payout and house_profit are documented as cached
 * aggregates "written only by the draw and settlement services". In fact nothing writes them: a draw
 * that took four bets and paid 27,000 THB still shows Bets 0, Stake 0, Payout 0, House profit 0 on
 * the admin Draws list and in the pipeline widget. No money decision reads those columns (the money
 * is in bets, wallets and the ledger, and the settlement run carries its own totals), but an operator
 * watching a live draw needs the turnover and the payout on that page to be the real ones.
 *
 * ============================================================================
 * WHAT IT DOES - AND DOES NOT
 * ============================================================================
 * It READS bets (and nothing about a wallet or the ledger) and WRITES only those four cached columns
 * on `draws`, with a plain UPDATE, so no model event, no lifecycle transition and no observer runs.
 * It is idempotent: it recomputes from the source rows every time and writes only when a value differs.
 *
 *   total_bets            number of bets of the draw that still stand (not soft-deleted, not
 *                         cancelled, not refunded - a returned stake is not turnover)
 *   total_amount_wagered  the sum of their stakes
 *   total_payout          the sum of actual_payout over the draw's WON bets, i.e. what settlement paid
 *   house_profit          wagered - payout, ONLY once the draw is completed. Before that the prize
 *                         side is not final, so a "profit" would be the stake total and would mislead.
 *
 * Draws that cannot hold bets (scheduled, cancelled) are skipped. Without --draw, only draws from the
 * last 60 days are refreshed, so the run stays cheap as history grows.
 */
final class RefreshDrawTotalsCommand extends Command
{
    private const WINDOW_DAYS = 60;

    protected $signature = 'lottery:refresh-draw-totals
        {--draw= : Refresh one draw, by id, whatever its age}
        {--dry-run : Show what would change without writing}';

    protected $description = 'Recompute the cached per-draw totals (bets, staked, paid, house profit) shown on the admin Draws page';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $only = $this->option('draw');

        if ($only !== null && (! is_string($only) || ! ctype_digit($only))) {
            $this->error('--draw= must be a draw id.');

            return self::FAILURE;
        }

        $draws = DB::table('draws')
            ->whereNotIn('status', [DrawStatus::Scheduled->value, DrawStatus::Cancelled->value])
            ->when(
                $only !== null,
                fn ($query) => $query->where('id', (int) $only),
                fn ($query) => $query->where('scheduled_at', '>=', Carbon::now()->subDays(self::WINDOW_DAYS)),
            )
            ->orderBy('id')
            ->get(['id', 'draw_number', 'status', 'total_bets', 'total_amount_wagered', 'total_payout', 'house_profit']);

        $changed = 0;
        $failed = 0;

        foreach ($draws as $draw) {
            try {
                $changed += $this->refreshOne($draw, $dryRun) ? 1 : 0;
            } catch (Throwable $e) {
                $failed++;
                $this->error(sprintf('draw %d: %s', (int) $draw->id, $e->getMessage()));
            }
        }

        $this->info(sprintf(
            'Draw totals%s: %d draw(s) examined, %d %s, %d failed.',
            $dryRun ? ' (dry run)' : '',
            $draws->count(),
            $changed,
            $dryRun ? 'would change' : 'updated',
            $failed,
        ));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function refreshOne(object $draw, bool $dryRun): bool
    {
        $totals = DB::table('bets')
            ->where('draw_id', (int) $draw->id)
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->selectRaw('COUNT(*) AS bets_count')
            ->selectRaw('COALESCE(SUM(stake_amount), 0) AS staked')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN actual_payout ELSE 0 END), 0) AS paid', ['won'])
            ->first();

        $bets = (int) ($totals->bets_count ?? 0);
        $staked = $this->money($totals->staked ?? 0);
        $paid = $this->money($totals->paid ?? 0);

        $update = [];
        if ($bets !== (int) $draw->total_bets) {
            $update['total_bets'] = $bets;
        }
        if (bccomp($staked, $this->money($draw->total_amount_wagered), 2) !== 0) {
            $update['total_amount_wagered'] = $staked;
        }
        if (bccomp($paid, $this->money($draw->total_payout), 2) !== 0) {
            $update['total_payout'] = $paid;
        }
        if ((string) $draw->status === DrawStatus::Completed->value) {
            $profit = bcsub($staked, $paid, 2);
            if (bccomp($profit, $this->money($draw->house_profit), 2) !== 0) {
                $update['house_profit'] = $profit;
            }
        }

        if ($update === []) {
            return false;
        }

        $this->line(sprintf(
            '  draw %d (%s, %s): %s',
            (int) $draw->id,
            (string) $draw->draw_number,
            (string) $draw->status,
            json_encode($update, JSON_UNESCAPED_SLASHES),
        ));

        if (! $dryRun) {
            DB::table('draws')->where('id', (int) $draw->id)->update($update);
        }

        return true;
    }

    /**
     * Any numeric DB value as a two-place decimal string. MySQL hands DECIMAL back as an exact string, which
     * stays exact through bcmath; sqlite hands back numbers, which are formatted.
     */
    private function money(mixed $value): string
    {
        if (is_string($value) && preg_match('/\A-?\d+(?:\.\d+)?\z/', $value) === 1) {
            $string = bcadd($value, '0', 2);
        } elseif (is_int($value) || is_float($value)) {
            $string = number_format((float) $value, 2, '.', '');
        } else {
            $string = '0.00';
        }

        return $string === '-0.00' ? '0.00' : $string;
    }
}
