<?php

declare(strict_types=1);

namespace App\Services\Lottery;

/**
 * Unified PCSO Lottery Service Orchestrator.
 */
class PcsoLotteryService
{
    public function __construct(
        public readonly PcsoLotteryResultService $results,
        public readonly PcsoLotteryDateService $dates,
        public readonly PcsoLotteryHistoryService $history,
        public readonly PcsoLotterySearchService $search,
        public readonly PcsoLotterySourceService $sources,
        public readonly PcsoLotteryImportService $importer,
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
