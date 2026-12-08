<?php

declare(strict_types=1);

namespace App\Services\Lottery;

/**
 * Unified Weekly Lottery Service Orchestrator.
 */
class WeeklyLotteryService
{
    public function __construct(
        public readonly WeeklyLotteryResultService $results,
        public readonly WeeklyLotteryDateService $dates,
        public readonly WeeklyLotteryHistoryService $history,
        public readonly WeeklyLotterySearchService $search,
        public readonly WeeklyLotterySourceService $sources,
        public readonly WeeklyLotteryImportService $importer,
        public readonly WeeklyResultIntegrityService $integrity,
    ) {
    }

    /**
     * The lane's current public result, as the same projection every lane serves.
     *
     * @return array<string, mixed>
     */
    public function latestResult(): array
    {
        return $this->results->currentResult();
    }

    /**
     * One draw's public result by its reference.
     *
     * @return array<string, mixed>
     */
    public function findDraw(string $drawReference): array
    {
        return $this->results->resultForReference($drawReference);
    }

    /**
     * One page of a year's history. The year is a Buddhist Era year; the lane's
     * date service converts it, because it is the only place that does that
     * arithmetic.
     *
     * @return array<string, mixed>
     */
    public function archiveForYear(int $buddhistYear, int $page = 1): array
    {
        return $this->history->historyForYear($this->dates->toGregorianYear($buddhistYear), $page);
    }
}
