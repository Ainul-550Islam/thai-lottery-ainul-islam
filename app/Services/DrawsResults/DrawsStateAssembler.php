<?php

declare(strict_types=1);

namespace App\Services\DrawsResults;

use DateTimeImmutable;

/**
 * Turns the four lottery snapshots into the JSON the Draws & Results page renders.
 *
 * THIS CLASS TOUCHES NO DATABASE, NO CACHE, NO CONFIG AND NO CLOCK
 * Everything it needs is passed in, so every rule below is testable with plain
 * PHP. That matters because these rules decide what a player is told about money:
 * which draw is "next", whether a lottery is "empty" or "unavailable", which rows
 * are flagged as sample data.
 *
 * THE STATE (what the page's JavaScript consumes)
 *
 *   generatedAt   when this state was assembled (ISO-8601)
 *   timezone      the timezone every date on the page is shown in
 *   live          the GLO-bound hero: the next GLO draw plus the live stream URL
 *                 the platform's own GloLiveDrawService accepted (or null)
 *   upcoming      the next draw of each lottery, or null where the lane has no
 *                 schedule (PCSO declares none, and none is invented)
 *   nearest       key of the lottery whose next draw is soonest - what the
 *                 "All Lotteries" countdown shows
 *   latest        newest rows of every lottery, grouped in display order
 *   history       per-lottery rows for "Draw Results by Lottery"
 *   drawDates     every draw day (union) for the calendar dots
 *   drawDatesBy   the same, per lottery, for the tab-aware calendar
 *   sources       per lottery: ok | empty | unavailable
 *   sample        true when any row shown comes from a fixture source
 *
 * "EMPTY" IS NOT "UNAVAILABLE"
 * A lottery with nothing published yet is `empty`; one whose lane could not be
 * read is `unavailable`. The page words them differently so an outage is never
 * dressed up as "no results yet".
 *
 * NOTHING IS INVENTED
 * A missing next draw stays null, a missing jackpot stays null, a lottery that was
 * not supplied is `unavailable`. There is no default draw time, no placeholder
 * number and no "typical" schedule anywhere in this class.
 */
final class DrawsStateAssembler
{
    /** Display order of the lotteries and the keys the page's JavaScript uses. */
    public const ORDER = ['glo', 's88', 'lao', 'pcso'];

    /**
     * @param  array<string, string>  $labels  page key => display label
     */
    public function __construct(
        private readonly array $labels = [
            'glo' => 'GLO L6',
            's88' => 'Speed 88',
            'lao' => 'Lao-Hanoi 4D',
            'pcso' => 'PCSO 6D',
        ],
        private readonly int $latestPerLottery = 4,
        private readonly int $historyPerLottery = 8,
    ) {}

    /**
     * @param  array<string, LotterySnapshot>  $snapshots  keyed by page key; a missing key is unavailable
     * @param  string|null  $streamUrl  an https embed URL already accepted by GloLiveDrawService, or null
     * @return array<string, mixed>
     */
    public function assemble(array $snapshots, ?string $streamUrl, DateTimeImmutable $now, string $timezone): array
    {
        $latest = [];
        $history = [];
        $upcoming = [];
        $sources = [];
        $datesBy = [];
        $union = [];
        $sample = false;

        foreach (self::ORDER as $key) {
            $snapshot = $snapshots[$key] ?? LotterySnapshot::unavailable($key);

            foreach (array_slice($snapshot->latest, 0, max(0, $this->latestPerLottery)) as $row) {
                // The lottery key is set here, not trusted from the reader: a row
                // can never be filed under a tab it does not belong to.
                $row['lottery'] = $key;
                $latest[] = $row;
                $sample = $sample || ($row['sample'] ?? false) === true;
            }

            $rows = array_slice($snapshot->history, 0, max(0, $this->historyPerLottery));
            foreach ($rows as $row) {
                $sample = $sample || ($row['sample'] ?? false) === true;
            }
            $history[$key] = $rows;

            $next = $snapshot->next;
            $upcoming[$key] = $next !== null && is_string($next['drawAt'] ?? null) && $next['drawAt'] !== ''
                ? [
                    'lottery' => $key,
                    'title' => $this->label($key),
                    'drawNo' => $next['drawNo'] ?? null,
                    'drawAt' => $next['drawAt'],
                ]
                : null;

            $sources[$key] = ! $snapshot->available
                ? 'unavailable'
                : ($snapshot->hasResults() ? 'ok' : 'empty');

            $dates = self::uniqueSorted($snapshot->dates);
            $datesBy[$key] = $dates;
            $union = array_merge($union, $dates);
        }

        $gloNext = $upcoming['glo'];
        $live = ($gloNext !== null || $streamUrl !== null)
            ? [
                'lottery' => 'glo',
                'title' => $this->label('glo'),
                'drawNo' => $gloNext['drawNo'] ?? null,
                'drawAt' => $gloNext['drawAt'] ?? null,
                'streamUrl' => $streamUrl,
            ]
            : null;

        return [
            'generatedAt' => $now->format(DATE_ATOM),
            'timezone' => $timezone,
            'live' => $live,
            'upcoming' => $upcoming,
            'nearest' => $this->nearest($upcoming, $now),
            'latest' => $latest,
            'history' => $history,
            'drawDates' => self::uniqueSorted($union),
            'drawDatesBy' => $datesBy,
            'sources' => $sources,
            'sample' => $sample,
        ];
    }

    /**
     * Key of the lottery whose next draw is soonest AFTER $now, or null.
     *
     * A draw whose time has already passed is not "next": it is waiting for its
     * result, and the page moves on to the one after it rather than showing a
     * countdown stuck at zero. Ties go to the earlier lottery in ORDER.
     *
     * @param  array<string, array<string, mixed>|null>  $upcoming
     */
    private function nearest(array $upcoming, DateTimeImmutable $now): ?string
    {
        $best = null;
        $bestAt = null;

        foreach (self::ORDER as $key) {
            $next = $upcoming[$key] ?? null;

            if ($next === null) {
                continue;
            }

            $at = strtotime((string) $next['drawAt']);

            if ($at === false || $at <= $now->getTimestamp()) {
                continue;
            }

            if ($bestAt === null || $at < $bestAt) {
                $best = $key;
                $bestAt = $at;
            }
        }

        return $best;
    }

    private function label(string $key): string
    {
        return $this->labels[$key] ?? strtoupper($key);
    }

    /**
     * @param  list<string>  $dates
     * @return list<string>
     */
    private static function uniqueSorted(array $dates): array
    {
        $dates = array_values(array_unique(array_filter(
            $dates,
            static fn (mixed $date): bool => is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1,
        )));
        sort($dates, SORT_STRING);

        return $dates;
    }
}
