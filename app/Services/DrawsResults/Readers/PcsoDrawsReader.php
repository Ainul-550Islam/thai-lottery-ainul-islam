<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\Readers;

use App\Models\PcsoLotteryDraw;
use App\Services\DrawsResults\LotteryDrawsReader;
use App\Services\DrawsResults\LotterySnapshot;
use App\Services\DrawsResults\Support\PcsoSchedule;
use App\Services\DrawsResults\Support\RowFactory;
use App\Services\Lottery\PcsoLotteryResultService;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Route;

/**
 * PCSO 6D for the Draws & Results overview.
 *
 * THE LANE'S OWN VISIBILITY RULE, NOT A COPY OF IT
 * PcsoLotteryResultService::publiclyVisibleQuery() is the base query every public PCSO
 * read starts from: publicly-live publication state, a draw date that is not in the
 * future, a VERIFIED result version from a publishable source, and a current result
 * row. Its own docblock says why it is exposed - "two places deciding independently
 * what 'public' means is how an unpublished draw eventually leaks through the one that
 * was not updated". This reader starts from it and adds only what the 6D tab needs.
 *
 * THE 6D TAB SHOWS 6D DRAWS
 * PCSO runs its 6D/4D/3D/2D categories independently and a draw can leave a category
 * "Off" (stored as NULL, which is not zero). A draw whose 6D is Off has no 6D number
 * to show, so it is left out of this tab instead of being rendered as 000000.
 *
 * THE NEXT DRAW COMES ONLY FROM A DECLARED SCHEDULE
 * config('pcso_lottery.draw_times') is explicitly not a schedule, so the lane has no
 * upcoming-draw source. The operator can DECLARE one for the countdown
 * (config('draws_results.lotteries.pcso.schedule'), see PcsoSchedule); with none
 * declared, `next` is null and the countdown shows a dash. A guessed time is never
 * shown.
 *
 * WHEN WAS IT DRAWN
 * draw_date plus draw_time_local, read as a clock time in the draw's own timezone (a
 * PCSO draw is identified by date AND time, e.g. 14:00 / 17:00 / 21:00).
 */
final class PcsoDrawsReader implements LotteryDrawsReader
{
    public function __construct(
        private readonly PcsoLotteryResultService $results,
        private readonly ConfigRepository $config,
    ) {}

    public function key(): string
    {
        return 'pcso';
    }

    public function read(CarbonImmutable $now): LotterySnapshot
    {
        $timezone = $this->timezone();

        $want = max(
            (int) $this->config->get('draws_results.limits.history_per_lottery', 8),
            (int) $this->config->get('draws_results.limits.latest_per_lottery', 4),
        );

        $draws = $this->results->publiclyVisibleQuery()
            ->whereHas('results', static function ($query): void {
                $query->where('is_current', true)->whereNotNull('six_digit');
            })
            ->with($this->results->publicRelations())
            ->orderByDesc('draw_date')
            ->orderByDesc('draw_time_local')
            ->orderByDesc('id')
            ->limit($want)
            ->get();

        $latest = [];
        $history = [];
        $resultRoute = Route::has('pcso-lottery.result');

        foreach ($draws as $draw) {
            if (! $draw instanceof PcsoLotteryDraw) {
                continue;
            }

            // The lane's cached public projection (keyed by result version, so a
            // correction can never be served from a stale entry).
            $projection = $this->results->projectDraw($draw);

            if (($projection['has_numbers'] ?? false) !== true) {
                continue;
            }

            $balls = RowFactory::balls($projection['numbers']['six_digit'] ?? null);

            if ($balls === null) {
                continue;
            }

            $reference = (string) $draw->draw_reference;
            $moment = RowFactory::localMoment(
                $draw->draw_date?->format('Y-m-d'),
                is_string($draw->draw_time_local) ? $draw->draw_time_local : null,
                (string) ($draw->draw_timezone ?: $timezone),
                $timezone,
            );
            $url = $resultRoute && $reference !== '' ? route('pcso-lottery.result', ['draw' => $reference]) : null;
            $sample = ($projection['provenance']['is_fixture'] ?? false) === true;

            $latest[] = RowFactory::latestRow('PCSO 6D', $reference, $moment, $balls, $url, $sample);
            $history[] = RowFactory::historyRow($reference, $moment, $balls, null, $url, $sample);
        }

        return new LotterySnapshot(
            key: 'pcso',
            latest: $latest,
            history: $history,
            next: $this->nextDraw($now, $timezone),
            dates: $this->drawDays($now),
        );
    }

    /**
     * @return array{drawNo: string|null, drawAt: string|null}|null
     */
    private function nextDraw(CarbonImmutable $now, string $timezone): ?array
    {
        $next = PcsoSchedule::fromConfig((array) $this->config->get('draws_results.lotteries.pcso.schedule', []))->next($now);

        if ($next === null) {
            return null;
        }

        // No reference exists for a draw that has not happened, and none is invented.
        return ['drawNo' => null, 'drawAt' => RowFactory::moment($next, $timezone)['at']];
    }

    /**
     * Publicly visible PCSO draw days in the calendar window. draw_date is already an
     * exact 'Y-m-d' business date, so no timezone arithmetic applies.
     *
     * @return list<string>
     */
    private function drawDays(CarbonImmutable $now): array
    {
        $from = $now->subMonths(max(0, (int) $this->config->get('draws_results.limits.calendar_months_back', 3)))->startOfMonth()->format('Y-m-d');
        $to = $now->addMonths(max(0, (int) $this->config->get('draws_results.limits.calendar_months_ahead', 3)))->endOfMonth()->format('Y-m-d');
        $max = max(1, (int) $this->config->get('draws_results.limits.calendar_max_rows', 6000));

        $days = [];

        $this->results->publiclyVisibleQuery()
            ->whereBetween('draw_date', [$from, $to])
            ->distinct()
            ->orderBy('draw_date')
            ->limit($max)
            ->pluck('draw_date')
            ->each(static function (mixed $value) use (&$days): void {
                // The accessor may hand back a date object or the raw column; either
                // way the business date is its first ten characters.
                $date = $value instanceof DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);

                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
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
