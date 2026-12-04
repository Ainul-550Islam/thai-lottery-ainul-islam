<?php

declare(strict_types=1);

namespace App\Services\DrawsResults;

/**
 * What ONE lottery contributes to the Draws & Results page.
 *
 * WHY A VALUE OBJECT BETWEEN THE READERS AND THE PAGE STATE
 * The four lotteries live in three different lanes with three different storage
 * shapes (draws + draw_results, game_result_imports + draws, pcso_lottery_*).
 * Each reader turns its own lane into this one shape, and DrawsStateAssembler -
 * which touches no database at all - turns four of these into the JSON the page
 * renders. That split is what makes the assembly rules testable without a
 * database and keeps every lane's visibility rule inside that lane's reader.
 *
 * ROW SHAPES (plain arrays, because they are serialised to JSON as they are)
 *
 *   latest row   lottery, label, drawNo, at, date, balls[], url, sample
 *   history row  drawNo, at, date, balls[], jackpot, url, sample
 *   next         drawNo, drawAt
 *
 *   at       ISO-8601 instant of the draw in the page timezone, or null when the
 *            lane does not know the time (the page then shows the date only)
 *   date     'Y-m-d' business date, or null
 *   balls    digit STRINGS, leading zeros intact - never integers
 *   jackpot  decimal STRING or null; null renders as a dash, never as 0
 *   sample   true when the row comes from a fixture/demo source. Such rows exist
 *            only outside production and the page says so.
 *
 * `available` is false when the reader could not read its lane at all. That is a
 * different fact from "the lane has no results yet" and the page words them
 * differently, so an outage is never presented as an empty lottery.
 */
final class LotterySnapshot
{
    /**
     * @param  list<array<string, mixed>>  $latest  newest first
     * @param  list<array<string, mixed>>  $history  newest first
     * @param  array{drawNo: string|null, drawAt: string|null}|null  $next
     * @param  list<string>  $dates  'Y-m-d' draw days in the page timezone
     */
    public function __construct(
        public readonly string $key,
        public readonly array $latest = [],
        public readonly array $history = [],
        public readonly ?array $next = null,
        public readonly array $dates = [],
        public readonly bool $available = true,
    ) {}

    /**
     * The lane could not be read. Carries no rows by construction.
     */
    public static function unavailable(string $key): self
    {
        return new self($key, [], [], null, [], false);
    }

    public function hasResults(): bool
    {
        return $this->latest !== [] || $this->history !== [];
    }
}
