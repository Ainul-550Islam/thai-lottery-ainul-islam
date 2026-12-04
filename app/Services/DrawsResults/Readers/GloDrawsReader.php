<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\Readers;

use App\Enums\DrawStatus;
use App\Models\Draw;
use App\Services\DrawsResults\LotteryDrawsReader;
use App\Services\DrawsResults\LotterySnapshot;
use App\Services\DrawsResults\Support\GloDrawScope;
use App\Services\DrawsResults\Support\GloResultPresenter;
use App\Services\DrawsResults\Support\RowFactory;
use App\Services\LotteryGames\GameRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * GLO L6 for the Draws & Results overview: the Thai government draws in `draws`.
 *
 * ONLY VERIFIED RESULTS ARE SHOWN, BY THE PLATFORM'S OWN RULE
 * A draw row existing is not a result being public. GloResultPresenter passes every
 * candidate through GloPublicResultService::sourceStateFor() - the SAME decision the
 * public /api/v1/glo/results endpoints make - and a draw whose state is UNAVAILABLE
 * (no verified provenance, or a fixture in production) is skipped here. A previous
 * version of this page read draw_results directly and would have shown an unverified
 * number to a player; that path is gone.
 *
 * WHICH DRAWS ARE "GLO": see GloDrawScope.
 *
 * THE NUMBERS
 *   latest row   the 2D number (draw_results.two_digit_back) as two balls, labelled
 *                "GLO L6 - 2D" as the design does; when the draw recorded no 2D, the
 *                six-digit first prize as six balls labelled "GLO L6"
 *   history row  the six-digit first prize (draw_results.first_prize)
 *   jackpot      the official first prize (GloResultPresenter::jackpot())
 *
 * Every digit/time decision is RowFactory's, covered by unit tests.
 */
final class GloDrawsReader implements LotteryDrawsReader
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

    public function read(CarbonImmutable $now): LotterySnapshot
    {
        $timezone = $this->timezone();
        $jackpot = $this->presenter->jackpot();

        $latest = [];
        $history = [];

        foreach ($this->verifiedRows($now, $timezone) as $row) {
            $face = RowFactory::gloFace($row['twoDigit'], (string) $row['first']);

            $latest[] = RowFactory::latestRow($face['label'], $row['drawNo'], $row['moment'], $face['balls'], $row['url'], $row['sample']);
            $history[] = RowFactory::historyRow($row['drawNo'], $row['moment'], str_split((string) $row['first']), $jackpot, $row['url'], $row['sample']);
        }

        return new LotterySnapshot(
            key: 'glo',
            latest: $latest,
            history: $history,
            next: $this->nextDraw($now, $timezone),
            dates: $this->drawDays($now, $timezone),
        );
    }

    /**
     * Newest verified results, at most `history_per_lottery` of them.
     *
     * @return list<array{drawNo: string, moment: array{at: string|null, date: string|null}, verified: bool, first: string|null, twoDigit: string|null, sample: bool, url: string|null}>
     */
    private function verifiedRows(CarbonImmutable $now, string $timezone): array
    {
        $want = max(
            (int) $this->config->get('draws_results.limits.history_per_lottery', 8),
            (int) $this->config->get('draws_results.limits.latest_per_lottery', 4),
        );
        $scan = max($want, (int) $this->config->get('draws_results.limits.scan_rows', 60));

        $draws = GloDrawScope::query($this->games->codes())
            ->whereIn('status', [DrawStatus::ResultPublished->value, DrawStatus::Completed->value])
            ->where('scheduled_at', '<=', $now)
            ->with('result')
            ->orderByDesc('scheduled_at')
            ->orderByDesc('id')
            ->limit($scan)
            ->get();

        $rows = [];

        foreach ($draws as $draw) {
            if ($draw->scheduled_at === null) {
                continue;
            }

            $presented = $this->presenter->present($draw, $draw->result, $timezone);

            if (! $presented['verified']) {
                continue;
            }

            $rows[] = $presented;

            if (count($rows) >= $want) {
                break;
            }
        }

        return $rows;
    }

    /**
     * The next GLO draw: the earliest one still in the future that has not been
     * published, completed or cancelled.
     *
     * This is NOT UpcomingDrawsService, on purpose. That service answers "which draw
     * would a bet placed now belong to", so it skips a draw whose betting window has
     * closed. A countdown must keep counting to a draw that has closed for betting but
     * has not happened yet.
     *
     * @return array{drawNo: string|null, drawAt: string|null}|null
     */
    private function nextDraw(CarbonImmutable $now, string $timezone): ?array
    {
        $draw = GloDrawScope::query($this->games->codes())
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
     *
     * @return list<string>
     */
    private function drawDays(CarbonImmutable $now, string $timezone): array
    {
        $from = $now->subMonths(max(0, (int) $this->config->get('draws_results.limits.calendar_months_back', 3)))->startOfMonth();
        $to = $now->addMonths(max(0, (int) $this->config->get('draws_results.limits.calendar_months_ahead', 3)))->endOfMonth();
        $max = max(1, (int) $this->config->get('draws_results.limits.calendar_max_rows', 6000));

        $days = [];

        GloDrawScope::query($this->games->codes())
            ->where('status', '!=', DrawStatus::Cancelled->value)
            ->whereBetween('scheduled_at', [$from, $to])
            ->orderBy('scheduled_at')
            ->limit($max)
            ->pluck('scheduled_at')
            ->each(static function (mixed $at) use (&$days, $timezone): void {
                // pluck() applies the model's datetime cast (Carbon), but a raw string
                // is accepted too so the calendar cannot silently go blank if that
                // behaviour ever differs between drivers.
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
