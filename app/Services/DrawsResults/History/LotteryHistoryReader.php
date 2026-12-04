<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\History;

use Carbon\CarbonImmutable;

/**
 * One page of ONE lottery's published draws, newest first.
 *
 * Each implementation applies its lane's own public-visibility rule exactly as the
 * lane's public API does (see the three readers); none of them writes anything.
 * They may throw: DrawsHistoryService turns that into "unavailable".
 */
interface LotteryHistoryReader
{
    public function key(): string;

    public function page(HistoryQuery $query, CarbonImmutable $now): HistoryPage;
}
