<?php

declare(strict_types=1);

namespace App\Services\DrawsResults;

use App\Events\DrawsResultsUpdated;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Makes the page hear about a change now instead of when its cache expires.
 *
 * WHAT IT DOES, AND ONLY AFTER THE COMMIT
 * It forgets the cached overview state and, when a RESULT (not merely a draw's
 * status) changed, raises DrawsResultsUpdated so open pages refresh at once. Both run
 * after the surrounding transaction commits: a cache forgotten inside the transaction
 * can be refilled by another request with the old, still-visible rows and then live
 * for a full TTL, and a nudge sent before the commit makes the page read data that is
 * not there yet.
 *
 * ONE NUDGE PER TWO SECONDS
 * An import that saves a hundred rows must not become a hundred broadcasts. The
 * cache's add() is the lock; the first caller in a window nudges, the rest only
 * forget the (already forgotten) key.
 *
 * IT CAN NEVER BREAK A PUBLICATION
 * This runs on the publication path of money-bearing lanes. Any failure here is
 * logged and swallowed: a page that stays stale for one TTL is a smaller harm than a
 * result that failed to publish because a cache was down.
 */
final class DrawsResultsCacheInvalidator
{
    private const NUDGE_LOCK = 'draws-results.nudge-lock';

    public function __construct(
        private readonly CacheRepository $cache,
        private readonly ConfigRepository $config,
        private readonly LoggerInterface $log,
    ) {}

    public function invalidate(bool $resultChanged): void
    {
        $run = function () use ($resultChanged): void {
            try {
                $this->cache->forget((string) $this->config->get('draws_results.cache.key', 'draws-results.state.v1'));

                if ($resultChanged && $this->cache->add(self::NUDGE_LOCK, 1, 2)) {
                    event(new DrawsResultsUpdated());
                }
            } catch (Throwable $e) {
                $this->log->warning('draws_results.invalidate_failed', [
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        };

        try {
            DB::afterCommit($run);
        } catch (Throwable) {
            // No transaction manager available (some console contexts): run now.
            $run();
        }
    }
}
