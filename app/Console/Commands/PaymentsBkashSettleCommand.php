<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Payment\BkashSettlementPollService;
use Illuminate\Console\Command;

/**
 * Settles bKash API-mode deposits from the server (see BkashSettlementPollService for why this has to exist).
 *
 *   php artisan payments:bkash-settle                  one sweep over the recent pending deposits
 *   php artisan payments:bkash-settle --reference=DEP-123   check one deposit
 *
 * A no-op unless BKASH_ENABLED=true, BKASH_MODE=api and the poll is on, so scheduling it everywhere is safe. Exit code 1
 * only when bKash's facts disagree with ours for some deposit (a conflict an operator must look at); a customer who has not
 * finished paying is not a failure.
 */
final class PaymentsBkashSettleCommand extends Command
{
    protected $signature = 'payments:bkash-settle
        {--reference= : Check one deposit by its reference instead of sweeping}
        {--limit= : Most deposits to check (default BKASH_SETTLEMENT_POLL_BATCH)}
        {--max-age= : Only deposits created within this many minutes (default BKASH_SETTLEMENT_POLL_MAX_AGE_MINUTES)}
        {--json : Print the report as JSON}';

    protected $description = 'Execute and verify pending bKash API deposits against bKash itself, and credit those bKash proves (idempotent).';

    public function handle(BkashSettlementPollService $poll): int
    {
        if (! $poll->enabled()) {
            $this->line('bKash settlement poll is off (needs BKASH_ENABLED=true, BKASH_MODE=api and BKASH_SETTLEMENT_POLL_ENABLED not false).');

            return self::SUCCESS;
        }

        $reference = trim((string) $this->option('reference'));

        if ($reference !== '') {
            $result = $poll->settle($reference);
            $report = ['enabled' => true, 'checked' => 1, 'counts' => [$result['outcome'] => 1], 'results' => [$result]];
        } else {
            $report = $poll->sweep($this->intOption('limit'), $this->intOption('max-age'));
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line('checked '.$report['checked'].' deposit(s): '.($report['counts'] === [] ? 'nothing waiting' : json_encode($report['counts'])));

            foreach ($report['results'] as $row) {
                if (! in_array($row['outcome'], [BkashSettlementPollService::WAITING, BkashSettlementPollService::SKIPPED], true)) {
                    $this->line('  '.$row['reference'].'  '.$row['outcome'].($row['detail'] !== null ? '  ('.$row['detail'].')' : ''));
                }
            }
        }

        return ($report['counts'][BkashSettlementPollService::CONFLICT] ?? 0) > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function intOption(string $name): ?int
    {
        $value = $this->option($name);

        return ($value !== null && $value !== '' && ctype_digit((string) $value)) ? (int) $value : null;
    }
}
