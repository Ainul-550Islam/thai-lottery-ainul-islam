<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\Readers;

use App\Enums\DrawStatus;
use App\Models\Draw;
use App\Models\GameResultImport;
use App\Services\DrawsResults\LotteryDrawsReader;
use App\Services\DrawsResults\LotterySnapshot;
use App\Services\DrawsResults\Support\RowFactory;
use App\Services\LotteryGames\GameRegistry;
use App\Services\LotteryGames\GameResultIngestionService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;

/**
 * One digit game (Speed 88, Lao-Hanoi 4D) for the Draws & Results overview.
 *
 * ONE CLASS, TWO INSTANCES
 * The two games share every rule; only the page key, the game code and the label
 * differ, and those come from config('draws_results.lotteries'). A second class would
 * be a second copy of the visibility rule below.
 *
 * ONLY PUBLISHED IMPORTS ARE SHOWN - THE SAME RULE AS THE PUBLIC FEED
 * Results reach a digit game through one path: a provider payload is staged, then
 * published under four eyes. GameResultController (the game results API) serves only
 * `published` rows and says why: a staged row is an unconfirmed claim, and serving it
 * would tell players what they won before two operators agreed it was true. This
 * reader goes through the same GameResultIngestionService::recent() and applies the
 * same `published` filter (RowFactory::publishedByDraw), so the page and the API
 * cannot disagree.
 *
 * WHEN WAS IT DRAWN
 * A published import carries a draw number, not a time. The time is the scheduled_at
 * of the draws row with that number (matched on draw_code OR draw_number, exactly as
 * the ingestion service matches it). When no draws row is found the import's
 * published_at is used, and when that is missing too the row carries no time and the
 * page shows a dash rather than a made-up one.
 *
 * NO JACKPOT
 * Digit games have payout multipliers, not jackpots (and config/lottery_games.php
 * still declares those as REQUIRED_INPUT), so the jackpot is null: rendered as a dash,
 * never as 0. The draw links to its detail page (player.draws-results.game-draw).
 */
final class DigitGameDrawsReader implements LotteryDrawsReader
{
    public function __construct(
        private readonly string $key,
        private readonly string $gameCode,
        private readonly string $label,
        private readonly GameRegistry $registry,
        private readonly GameResultIngestionService $ingestion,
        private readonly ConfigRepository $config,
    ) {}

    public function key(): string
    {
        return $this->key;
    }

    public function read(CarbonImmutable $now): LotterySnapshot
    {
        // A code this deployment does not declare is not "empty": the lane is absent.
        // (A declared game with no published result is simply empty.)
        if (! $this->registry->declares($this->gameCode)) {
            return LotterySnapshot::unavailable($this->key);
        }

        $timezone = $this->timezone();
        $detailRoute = Route::has('player.draws-results.game-draw');

        $latest = [];
        $history = [];

        foreach ($this->publishedItems($timezone) as $item) {
            $url = $detailRoute ? route('player.draws-results.game-draw', ['game' => $this->key, 'draw' => $item['drawNo']]) : null;
            $moment = ['at' => $item['at'], 'date' => $item['date']];

            $latest[] = RowFactory::latestRow($this->label, $item['drawNo'], $moment, str_split($item['digits']), $url, $item['sample']);
            $history[] = RowFactory::historyRow($item['drawNo'], $moment, str_split($item['digits']), null, $url, $item['sample']);
        }

        return new LotterySnapshot(
            key: $this->key,
            latest: $latest,
            history: $history,
            next: $this->nextDraw($now, $timezone),
            dates: $this->drawDays($now, $timezone),
        );
    }

    /**
     * Newest published results, newest DRAW first, at most `history_per_lottery`.
     *
     * @return list<array{drawNo: string, digits: string, at: string|null, date: string|null, sample: bool}>
     */
    private function publishedItems(string $timezone): array
    {
        $want = max(
            (int) $this->config->get('draws_results.limits.history_per_lottery', 8),
            (int) $this->config->get('draws_results.limits.latest_per_lottery', 4),
        );
        $scan = max($want, (int) $this->config->get('draws_results.limits.import_scan_rows', 200));

        $published = RowFactory::publishedByDraw(
            $this->ingestion->recent($this->gameCode, $scan),
            GameResultImport::STATUS_PUBLISHED,
        );

        if ($published === []) {
            return [];
        }

        $draws = $this->drawsByNumber(array_map('strval', array_keys($published)));
        $items = [];

        foreach ($published as $drawNo => $row) {
            $draw = $draws[(string) $drawNo] ?? null;
            $source = $draw !== null && $draw->scheduled_at !== null ? $draw->scheduled_at : ($row['published_at'] ?? null);
            $moment = RowFactory::moment($source instanceof \DateTimeInterface || is_string($source) ? $source : null, $timezone);

            $items[] = [
                'drawNo' => (string) $drawNo,
                'digits' => (string) $row['digits'],
                'at' => $moment['at'],
                'date' => $moment['date'],
                'sample' => RowFactory::isSampleSource($row['source'] ?? null),
                'ts' => $moment['at'] !== null ? (int) strtotime($moment['at']) : 0,
                'importId' => (int) ($row['import_id'] ?? 0),
            ];
        }

        return array_map(static fn (array $item): array => [
            'drawNo' => $item['drawNo'],
            'digits' => $item['digits'],
            'at' => $item['at'],
            'date' => $item['date'],
            'sample' => $item['sample'],
        ], array_slice(RowFactory::sortNewestFirst($items), 0, $want));
    }

    /**
     * The draws rows these draw numbers refer to, indexed by draw number AND by
     * draw_code, matching GameResultIngestionService::drawFor() exactly.
     *
     * @param  list<string>  $drawNumbers
     * @return array<string, Draw>
     */
    private function drawsByNumber(array $drawNumbers): array
    {
        $draws = Draw::query()
            ->where('game_type', $this->gameCode)
            ->where(static function (Builder $query) use ($drawNumbers): void {
                $query->whereIn('draw_code', $drawNumbers)->orWhereIn('draw_number', $drawNumbers);
            })
            ->get();

        $byNumber = [];

        foreach ($draws as $draw) {
            $byNumber[(string) $draw->draw_number] = $draw;

            $code = $draw->getAttributes()['draw_code'] ?? null;

            if (is_string($code) && $code !== '') {
                $byNumber[$code] ??= $draw;
            }
        }

        return $byNumber;
    }

    /**
     * The next draw of this game: the earliest one in the future that has not been
     * published, completed or cancelled.
     *
     * Not UpcomingDrawsService - that one skips a draw whose betting window has
     * closed, because it answers "which draw would a bet belong to". A countdown has
     * to keep counting to a draw that has closed for betting but not yet run.
     *
     * @return array{drawNo: string|null, drawAt: string|null}|null
     */
    private function nextDraw(CarbonImmutable $now, string $timezone): ?array
    {
        $draw = Draw::query()
            ->where('game_type', $this->gameCode)
            ->whereNotIn('status', [
                DrawStatus::ResultPublished->value,
                DrawStatus::Completed->value,
                DrawStatus::Cancelled->value,
            ])
            ->where('scheduled_at', '>', $now)
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->first();

        if (! $draw instanceof Draw || $draw->scheduled_at === null) {
            return null;
        }

        return [
            'drawNo' => (string) $draw->draw_number,
            'drawAt' => RowFactory::moment($draw->scheduled_at, $timezone)['at'],
        ];
    }

    /**
     * Draw days (page timezone) in the calendar window, cancelled draws excluded.
     * The query is bounded by calendar_max_rows because a fast game can have many
     * draws a day.
     *
     * @return list<string>
     */
    private function drawDays(CarbonImmutable $now, string $timezone): array
    {
        $from = $now->subMonths(max(0, (int) $this->config->get('draws_results.limits.calendar_months_back', 3)))->startOfMonth();
        $to = $now->addMonths(max(0, (int) $this->config->get('draws_results.limits.calendar_months_ahead', 3)))->endOfMonth();
        $max = max(1, (int) $this->config->get('draws_results.limits.calendar_max_rows', 6000));

        $days = [];

        Draw::query()
            ->where('game_type', $this->gameCode)
            ->where('status', '!=', DrawStatus::Cancelled->value)
            ->whereBetween('scheduled_at', [$from, $to])
            ->orderBy('scheduled_at')
            ->limit($max)
            ->pluck('scheduled_at')
            ->each(static function (mixed $at) use (&$days, $timezone): void {
                $date = RowFactory::moment($at instanceof \DateTimeInterface || is_string($at) ? $at : null, $timezone)['date'];

                if ($date !== null) {
                    $days[$date] = true;
                }
            });

        return array_keys($days);
    }

    private function timezone(): string
    {
        return (string) $this->config->get('draws_results.timezone', 'Asia/Bangkok');
    }
}
