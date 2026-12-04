<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\Readers;

use App\Services\DrawsResults\LotteryDrawsReader;
use App\Services\DrawsResults\LotterySnapshot;
use Carbon\CarbonImmutable;

/**
 * A lottery that is switched off (config('draws_results.lotteries.<key>.enabled'))
 * or has no game code configured.
 *
 * It answers "nothing published", which the page words as "No results published
 * yet." - the truthful statement for a lottery this deployment does not run. It is
 * deliberately NOT `unavailable`: that wording means "the lane broke", and a
 * lottery that was switched off on purpose has not broken.
 */
final class EmptyDrawsReader implements LotteryDrawsReader
{
    public function __construct(private readonly string $key) {}

    public function key(): string
    {
        return $this->key;
    }

    public function read(CarbonImmutable $now): LotterySnapshot
    {
        return new LotterySnapshot($this->key);
    }
}
