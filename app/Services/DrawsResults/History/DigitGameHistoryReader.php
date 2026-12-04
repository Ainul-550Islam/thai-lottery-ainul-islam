<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\History;

use App\Enums\DrawStatus;
use App\Models\Draw;
use App\Services\DrawsResults\Support\DigitGameResultSource;
use App\Services\DrawsResults\Support\RowFactory;
use App\Services\LotteryGames\GameRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Route;

/**
 * Speed 88 / Lao-Hanoi 4D Results History: draws that have a published result.
 *
 * WHY THE PAGES ARE BUILT FROM DRAWS, NOT FROM IMPORTS
 * A history page is "the draws of this game, newest first, inside a date range". The
 * draw row owns the time (scheduled_at) and, once a result is published through the
 * confirmation boundary, its status is result_published / completed - the same
 * statuses GLO history pages on. Paging the draws gives exact SQL paging, date
 * filtering and ordering; the digits are then attached from the PUBLISHED import of
 * each draw on the page in one query (DigitGameResultSource: same `published`-only
 * rule as the public feed).
 *
 * A draw that is published but whose import yields no digits is shown as a `pending`
 * row without numbers rather than as a result it cannot back up.
 */
final class DigitGameHistoryReader implements LotteryHistoryReader
{
    public function __construct(
        private readonly string $key,
        private readonly string $gameCode,
        private readonly GameRegistry $registry,
        private readonly DigitGameResultSource $results,
        private readonly ConfigRepository $config,
    ) {}

    public function key(): string
    {
        return $this->key;
    }

    public function page(HistoryQuery $query, CarbonImmutable $now): HistoryPage
    {
        if (! $this->registry->declares($this->gameCode)) {
            throw new HistoryUnavailable('Game '.$this->gameCode.' is not declared.');
        }

        $timezone = (string) $this->config->get('draws_results.timezone', 'Asia/Bangkok');
        [$from, $to] = $query->range((string) $this->config->get('app.timezone', 'UTC'));

        $base = Draw::query()
            ->where('game_type', $this->gameCode)
            ->whereIn('status', [DrawStatus::ResultPublished->value, DrawStatus::Completed->value])
            ->where('scheduled_at', '>=', $from)
            ->where('scheduled_at', '<=', $to !== null && $to < $now ? $to : $now);

        $total = (clone $base)->count();

        $draws = $base
            ->orderByDesc('scheduled_at')
            ->orderByDesc('id')
            ->forPage($query->page, $query->perPage)
            ->get();

        $keys = [];

        foreach ($draws as $draw) {
            $keys[] = (string) $draw->draw_number;
            $code = $draw->getAttributes()['draw_code'] ?? null;

            if (is_string($code) && $code !== '') {
                $keys[] = $code;
            }
        }

        $published = $this->results->publishedFor($this->gameCode, $keys);
        $detailRoute = Route::has('player.draws-results.game-draw');
        $rows = [];

        foreach ($draws as $draw) {
            $drawNo = (string) $draw->draw_number;
            $code = $draw->getAttributes()['draw_code'] ?? null;
            $result = $published[$drawNo] ?? (is_string($code) ? ($published[$code] ?? null) : null);
            $moment = RowFactory::moment($draw->scheduled_at, $timezone);
            $url = $detailRoute && $result !== null
                ? route('player.draws-results.game-draw', ['game' => $this->key, 'draw' => $drawNo])
                : null;

            $rows[] = $result === null
                ? RowFactory::historyRow($drawNo, $moment, [], null, null, false, [], 'pending')
                : RowFactory::historyRow($drawNo, $moment, str_split($result['digits']), null, $url, RowFactory::isSampleSource($result['source']));
        }

        return new HistoryPage($query, $rows, $total);
    }
}
