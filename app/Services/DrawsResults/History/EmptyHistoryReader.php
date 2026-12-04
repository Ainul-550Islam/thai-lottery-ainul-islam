<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\History;

use Carbon\CarbonImmutable;

/**
 * History of a lottery that is switched off (config('draws_results.lotteries.<key>.enabled'))
 * or has no game code configured: an empty page, the truthful answer for a lottery
 * this deployment does not run. Not "unavailable" - nothing has broken.
 */
final class EmptyHistoryReader implements LotteryHistoryReader
{
    public function __construct(private readonly string $key) {}

    public function key(): string
    {
        return $this->key;
    }

    public function page(HistoryQuery $query, CarbonImmutable $now): HistoryPage
    {
        return new HistoryPage($query, [], 0);
    }
}
