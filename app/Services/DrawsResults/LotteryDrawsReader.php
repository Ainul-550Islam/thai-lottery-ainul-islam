<?php

declare(strict_types=1);

namespace App\Services\DrawsResults;

use Carbon\CarbonImmutable;

/**
 * Reads ONE lottery for the Draws & Results page.
 *
 * Implementations own their lane's visibility rule and must apply it exactly as
 * the lane's own public API does: a result the lane would not serve publicly is
 * never returned here. A reader READS ONLY - it never creates, opens, closes,
 * publishes or corrects anything.
 *
 * A reader may throw. DrawsResultsStateService catches per lottery, so one broken
 * lane degrades to "unavailable" for that lottery instead of failing the page.
 */
interface LotteryDrawsReader
{
    /**
     * The page key of the lottery: glo | s88 | lao | pcso.
     */
    public function key(): string;

    public function read(CarbonImmutable $now): LotterySnapshot;
}
