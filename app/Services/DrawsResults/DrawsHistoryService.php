<?php

declare(strict_types=1);

namespace App\Services\DrawsResults;

use App\Services\DrawsResults\History\HistoryPage;
use App\Services\DrawsResults\History\HistoryQuery;
use App\Services\DrawsResults\History\HistoryUnavailable;
use App\Services\DrawsResults\History\LotteryHistoryReader;
use Carbon\CarbonImmutable;
use Closure;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * One page of one lottery's Results History.
 *
 * Readers are FACTORIES, resolved inside the try block, for the reason the state
 * service documents: a lane that cannot even be constructed must fail alone and
 * visibly ("temporarily unavailable") instead of taking the page down. The cause is
 * logged; the caller never receives it, because nothing in it is meant for a player.
 */
final class DrawsHistoryService
{
    /**
     * @param  array<string, Closure(): LotteryHistoryReader>  $readers  keyed by page key
     */
    public function __construct(
        private readonly array $readers,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * @throws HistoryUnavailable
     */
    public function page(HistoryQuery $query): HistoryPage
    {
        $factory = $this->readers[$query->lottery] ?? null;

        if ($factory === null) {
            throw new HistoryUnavailable('No history reader for '.$query->lottery.'.');
        }

        try {
            return $factory()->page($query, CarbonImmutable::now());
        } catch (Throwable $e) {
            $this->log->warning('draws_results.history_failed', [
                'lottery' => $query->lottery,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            throw new HistoryUnavailable('History for '.$query->lottery.' is unavailable.', 0, $e);
        }
    }
}
