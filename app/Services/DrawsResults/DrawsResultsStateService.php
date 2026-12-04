<?php

declare(strict_types=1);

namespace App\Services\DrawsResults;

use App\Services\Lottery\GloLiveDrawService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The real-data state of the player Draws & Results page.
 *
 * ONE ANSWER FOR THE PAGE AND FOR THE JSON ENDPOINTS
 * The Blade page renders state() inline for its first paint; the JSON endpoints
 * return the same array for the page's background refresh and for the mobile
 * app. One method means the two can never disagree.
 *
 * EACH LOTTERY FAILS ALONE
 * The readers are FACTORIES, resolved inside the try block, so a lane that cannot
 * even be constructed (a mis-bound dependency, a missing table) degrades to
 * `unavailable` for that lottery while the other three keep working. The page
 * would rather show three lotteries and an honest "temporarily unavailable" than
 * a 500.
 *
 * THE LIVE STREAM IS NEVER TAKEN FROM RAW CONFIG
 * GloLiveDrawService is the only place that turns the operator's configured URL
 * into something a page may embed: provider allow-list, canonical video id, https
 * only. Its docblock explains the failure it replaced (a pasted string reaching an
 * iframe). This service asks it for the embed URL and passes on exactly what it
 * returns - or null.
 *
 * CACHING
 * The state holds only public data, so one copy is cached for everybody (see
 * config/draws_results.php for the TTL and why it is short). `serverNow` is added
 * AFTER the cache so it is always fresh: the page uses it to correct a player's
 * wrong device clock for the countdown, and a cached value would make the
 * correction wrong by the cache age.
 */
final class DrawsResultsStateService
{
    /**
     * @param  array<string, Closure(): LotteryDrawsReader>  $readers  keyed by page key
     */
    public function __construct(
        private readonly array $readers,
        private readonly DrawsStateAssembler $assembler,
        private readonly GloLiveDrawService $liveDraw,
        private readonly CacheRepository $cache,
        private readonly ConfigRepository $config,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $state = $this->cachedState();
        $state['serverNow'] = CarbonImmutable::now()->toIso8601String();

        return $state;
    }

    /**
     * @return array<string, mixed>
     */
    private function cachedState(): array
    {
        if (! (bool) $this->config->get('draws_results.cache.enabled', true)) {
            return $this->build()['state'];
        }

        $key = (string) $this->config->get('draws_results.cache.key', 'draws-results.state.v1');
        $hit = $this->cache->get($key);

        if (is_array($hit)) {
            return $hit;
        }

        $built = $this->build();

        if ($built['cacheable']) {
            $this->cache->put($key, $built['state'], max(1, (int) $this->config->get('draws_results.cache.ttl_seconds', 20)));
        }

        return $built['state'];
    }

    /**
     * @return array{state: array<string, mixed>, cacheable: bool}
     */
    private function build(): array
    {
        $now = CarbonImmutable::now();
        $timezone = (string) $this->config->get('draws_results.timezone', 'Asia/Bangkok');

        $snapshots = [];

        foreach ($this->readers as $key => $factory) {
            try {
                $snapshots[$key] = $factory()->read($now);
            } catch (Throwable $e) {
                $this->log->warning('draws_results.reader_failed', [
                    'lottery' => $key,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);

                $snapshots[$key] = LotterySnapshot::unavailable($key);
            }
        }

        $state = $this->assembler->assemble($snapshots, $this->streamUrl(), $now, $timezone);

        // A state in which every lottery failed is an outage, not an answer: it is
        // served but never cached, so the next request retries immediately.
        $cacheable = in_array('ok', $state['sources'], true) || in_array('empty', $state['sources'], true);

        return ['state' => $state, 'cacheable' => $cacheable];
    }

    /**
     * The https embed URL the platform's live-stream service accepted, or null.
     */
    private function streamUrl(): ?string
    {
        try {
            $url = $this->liveDraw->liveStatus()['embed_url'] ?? null;
        } catch (Throwable $e) {
            $this->log->warning('draws_results.live_status_failed', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return null;
        }

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }
}
