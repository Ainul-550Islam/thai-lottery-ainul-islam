<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\History;

use App\Enums\DrawStatus;
use App\Services\DrawsResults\Support\GloDrawScope;
use App\Services\DrawsResults\Support\GloResultPresenter;
use App\Services\DrawsResults\Support\RowFactory;
use App\Services\LotteryGames\GameRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * GLO L6 Results History: draws that have a published result, newest first, paged.
 *
 * SAME PAGING AS THE PLATFORM'S OWN GLO HISTORY
 * GloPublicResultService::history() pages the draw rows in SQL and then decides per
 * row whether its result is verified. This does the same, for the same reason (the
 * verification decision cannot be expressed in SQL, and paging after filtering in PHP
 * would make the page count lie), with two differences: results are eager-loaded in
 * one query instead of one query per row, and the window/filters are HistoryQuery's.
 *
 * An UNVERIFIED result is shown as a `pending` row with no numbers - the draw
 * happened, its result is not publicly verified yet - exactly as the public API
 * reports has_result = false. It never shows a number it would not serve publicly.
 *
 * Each verified row also carries the 2D as an extra (the overview's GLO face).
 */
final class GloHistoryReader implements LotteryHistoryReader
{
    public function __construct(
        private readonly GloResultPresenter $presenter,
        private readonly GameRegistry $games,
        private readonly ConfigRepository $config,
    ) {}

    public function key(): string
    {
        return 'glo';
    }

    public function page(HistoryQuery $query, CarbonImmutable $now): HistoryPage
    {
        $timezone = (string) $this->config->get('draws_results.timezone', 'Asia/Bangkok');
        [$from, $to] = $query->range((string) $this->config->get('app.timezone', 'UTC'));

        $base = GloDrawScope::query($this->games->codes())
            ->whereIn('status', [DrawStatus::ResultPublished->value, DrawStatus::Completed->value])
            ->where('scheduled_at', '>=', $from)
            ->where('scheduled_at', '<=', $to !== null && $to < $now ? $to : $now);

        $total = (clone $base)->count();

        $draws = $base
            ->with('result')
            ->orderByDesc('scheduled_at')
            ->orderByDesc('id')
            ->forPage($query->page, $query->perPage)
            ->get();

        $jackpot = $this->presenter->jackpot();
        $rows = [];

        foreach ($draws as $draw) {
            $presented = $this->presenter->present($draw, $draw->result, $timezone);

            if (! $presented['verified']) {
                $rows[] = RowFactory::historyRow($presented['drawNo'], $presented['moment'], [], null, $presented['url'], false, [], 'pending');

                continue;
            }

            $extras = $presented['twoDigit'] !== null
                ? [['label' => '2D', 'balls' => str_split($presented['twoDigit'])]]
                : [];

            $rows[] = RowFactory::historyRow(
                $presented['drawNo'],
                $presented['moment'],
                str_split((string) $presented['first']),
                $jackpot,
                $presented['url'],
                $presented['sample'],
                $extras,
            );
        }

        return new HistoryPage($query, $rows, $total);
    }
}
