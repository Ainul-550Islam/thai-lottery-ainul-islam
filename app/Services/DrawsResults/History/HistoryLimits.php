<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\History;

/**
 * The bounds a Results History request is validated against.
 *
 * Plain values (from config('draws_results.history')) so HistoryQuery can be tested
 * without Laravel.
 */
final class HistoryLimits
{
    public function __construct(
        public readonly int $defaultPerPage = 20,
        public readonly int $maxPerPage = 50,
        public readonly int $windowDays = 730,
        public readonly int $maxSpanDays = 400,
        public readonly int $maxPage = 5000,
        public readonly string $timezone = 'Asia/Bangkok',
    ) {}

    /**
     * @param  array<string, mixed>  $config  config('draws_results.history')
     */
    public static function fromConfig(array $config, string $timezone): self
    {
        $max = max(1, (int) ($config['max_per_page'] ?? 50));

        return new self(
            defaultPerPage: max(1, min((int) ($config['per_page'] ?? 20), $max)),
            maxPerPage: $max,
            windowDays: max(1, (int) ($config['window_days'] ?? 730)),
            maxSpanDays: max(1, (int) ($config['max_span_days'] ?? 400)),
            maxPage: max(1, (int) ($config['max_page'] ?? 5000)),
            timezone: $timezone,
        );
    }
}
