<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\History;

use App\Models\PcsoLotteryDraw;
use App\Services\DrawsResults\Support\RowFactory;
use App\Services\Lottery\PcsoLotteryResultService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Route;

/**
 * PCSO 6D Results History, through the lane's own public-visibility query.
 *
 * PcsoLotteryResultService::publiclyVisibleQuery() decides what is public (publicly
 * live, not in the future, a verified result version from a publishable source, a
 * current result); this reader adds only the 6D filter, the date range and paging.
 * The range is on the lane's own draw_date (a business date), so it cannot disagree
 * with what the PCSO result pages show for that date.
 *
 * Draws whose 6D category was Off have no 6D number and are not part of this tab.
 */
final class PcsoHistoryReader implements LotteryHistoryReader
{
    public function __construct(
        private readonly PcsoLotteryResultService $results,
        private readonly ConfigRepository $config,
    ) {}

    public function key(): string
    {
        return 'pcso';
    }

    public function page(HistoryQuery $query, CarbonImmutable $now): HistoryPage
    {
        $timezone = (string) $this->config->get('draws_results.timezone', 'Asia/Bangkok');

        $base = $this->results->publiclyVisibleQuery()
            ->whereHas('results', static function ($q): void {
                $q->where('is_current', true)->whereNotNull('six_digit');
            })
            ->where('draw_date', '>=', $query->from);

        if ($query->to !== null) {
            $base->where('draw_date', '<=', $query->to);
        }

        $total = (clone $base)->count();

        $draws = $base
            ->with($this->results->publicRelations())
            ->orderByDesc('draw_date')
            ->orderByDesc('draw_time_local')
            ->orderByDesc('id')
            ->forPage($query->page, $query->perPage)
            ->get();

        $resultRoute = Route::has('pcso-lottery.result');
        $rows = [];

        foreach ($draws as $draw) {
            if (! $draw instanceof PcsoLotteryDraw) {
                continue;
            }

            $projection = $this->results->projectDraw($draw);
            $balls = ($projection['has_numbers'] ?? false) === true
                ? RowFactory::balls($projection['numbers']['six_digit'] ?? null)
                : null;

            $reference = (string) $draw->draw_reference;
            $moment = RowFactory::localMoment(
                $draw->draw_date?->format('Y-m-d'),
                is_string($draw->draw_time_local) ? $draw->draw_time_local : null,
                (string) ($draw->draw_timezone ?: $timezone),
                $timezone,
            );
            $url = $resultRoute && $reference !== '' ? route('pcso-lottery.result', ['draw' => $reference]) : null;

            $rows[] = $balls === null
                ? RowFactory::historyRow($reference, $moment, [], null, $url, false, [], 'pending')
                : RowFactory::historyRow($reference, $moment, $balls, null, $url, ($projection['provenance']['is_fixture'] ?? false) === true);
        }

        return new HistoryPage($query, $rows, $total);
    }
}
