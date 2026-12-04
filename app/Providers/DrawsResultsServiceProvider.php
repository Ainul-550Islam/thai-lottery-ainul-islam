<?php

declare(strict_types=1);

namespace App\Providers;

use App\Events\DrawResultPublished;
use App\Events\DrawStatusUpdated;
use App\Models\PcsoLotteryDraw;
use App\Services\DrawsResults\DrawsHistoryService;
use App\Services\DrawsResults\DrawsResultsCacheInvalidator;
use App\Services\DrawsResults\DrawsResultsStateService;
use App\Services\DrawsResults\DrawsStateAssembler;
use App\Services\DrawsResults\History\DigitGameHistoryReader;
use App\Services\DrawsResults\History\EmptyHistoryReader;
use App\Services\DrawsResults\History\GloHistoryReader;
use App\Services\DrawsResults\History\LotteryHistoryReader;
use App\Services\DrawsResults\History\PcsoHistoryReader;
use App\Services\DrawsResults\LotteryDrawsReader;
use App\Services\DrawsResults\Readers\DigitGameDrawsReader;
use App\Services\DrawsResults\Readers\EmptyDrawsReader;
use App\Services\DrawsResults\Readers\GloDrawsReader;
use App\Services\DrawsResults\Readers\PcsoDrawsReader;
use App\Services\DrawsResults\Support\GloResultPresenter;
use App\Services\Lottery\GloLiveDrawService;
use App\View\Composers\DrawsResultsComposer;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Wiring for the Draws & Results page lane, and nothing else.
 *
 * WHAT IT DOES
 *   register  binds the pure assembler, the overview state service and the history
 *             service (readers are passed as FACTORIES, so one lane that cannot be
 *             constructed fails alone), and shares one GLO presenter per process
 *   boot      defines the `draws-results` rate limiter, attaches the view composer to
 *             the page content, listens for result changes (to refresh the cache and
 *             nudge open pages at once) and loads routes/draws_results.php
 *
 * WHY A DEDICATED PROVIDER
 * One readable place that answers "what did this page add to the application", and one
 * line to remove to take it out again. It follows the arrangement the
 * PublicServicesServiceProvider documents: a lane that does not own routes/web.php
 * brings its own routes file and loads it itself.
 *
 * THE LISTENERS ONLY READ AND FORGET
 * They hand a changed-result signal to DrawsResultsCacheInvalidator and touch nothing
 * of the lane that raised it. DrawResultPublished covers GLO and the digit games (both
 * publish through the draw-result confirmation boundary); the PCSO lane publishes
 * through its own import service and raises no event, so its draw model's save is
 * listened to instead.
 */
final class DrawsResultsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(GloResultPresenter::class);

        $this->app->singleton(DrawsStateAssembler::class, function (): DrawsStateAssembler {
            return new DrawsStateAssembler(
                $this->labels(),
                max(1, (int) config('draws_results.limits.latest_per_lottery', 4)),
                max(1, (int) config('draws_results.limits.history_per_lottery', 8)),
            );
        });

        $this->app->singleton(DrawsResultsStateService::class, function (Application $app): DrawsResultsStateService {
            return new DrawsResultsStateService(
                $this->readerFactories($app),
                $app->make(DrawsStateAssembler::class),
                $app->make(GloLiveDrawService::class),
                $app->make('cache.store'),
                $app->make('config'),
                $app->make(LoggerInterface::class),
            );
        });

        $this->app->singleton(DrawsHistoryService::class, function (Application $app): DrawsHistoryService {
            return new DrawsHistoryService(
                $this->historyFactories($app),
                $app->make(LoggerInterface::class),
            );
        });
    }

    public function boot(): void
    {
        RateLimiter::for('draws-results', static function (Request $request): Limit {
            $perMinute = max(1, (int) config('draws_results.rate_limit_per_minute', 120));
            $user = $request->user();

            return Limit::perMinute($perMinute)->by(
                $user !== null ? 'user:'.$user->getAuthIdentifier() : 'ip:'.$request->ip(),
            );
        });

        // The page content is a partial the player's own wrapper includes; the
        // composer fills the overview's data wherever it is included (and never
        // overrides data a controller already passed).
        View::composer('player.draws-gold', DrawsResultsComposer::class);

        $this->listenForResultChanges();

        if ((bool) config('draws_results.enabled', true)) {
            $this->loadRoutesFrom(base_path('routes/draws_results.php'));
        }
    }

    /**
     * A published result (or a draw's status) changed: forget the cached overview and,
     * when it was a RESULT, nudge open pages. See DrawsResultsCacheInvalidator.
     */
    private function listenForResultChanges(): void
    {
        Event::listen(DrawResultPublished::class, static function (): void {
            app(DrawsResultsCacheInvalidator::class)->invalidate(true);
        });

        // A status change moves the "next draw" countdown, not a result: forget the
        // cache, do not nudge (the page's own refresh covers the countdown).
        Event::listen(DrawStatusUpdated::class, static function (): void {
            app(DrawsResultsCacheInvalidator::class)->invalidate(false);
        });

        // PCSO publishes (and corrects) through its own import service with a model
        // save and no event. current_result_version_id rotates on every publication
        // and correction; publication_status on every publish/retract.
        Event::listen('eloquent.saved: '.PcsoLotteryDraw::class, static function (PcsoLotteryDraw $draw): void {
            if ($draw->wasChanged(['publication_status', 'current_result_version_id'])) {
                app(DrawsResultsCacheInvalidator::class)->invalidate(true);
            }
        });
    }

    /**
     * @return array<string, string> page key => display label
     */
    private function labels(): array
    {
        $labels = [];

        foreach ((array) config('draws_results.lotteries', []) as $key => $lottery) {
            $labels[(string) $key] = (string) (is_array($lottery) ? ($lottery['label'] ?? strtoupper((string) $key)) : strtoupper((string) $key));
        }

        return $labels;
    }

    /**
     * One lazy factory per lottery, in display order.
     *
     * A factory runs inside DrawsResultsStateService's try block, so a lane whose
     * dependencies cannot be resolved degrades to "unavailable" for that lottery only.
     * A lottery switched off in config, or a digit game with no game code, gets an
     * EmptyDrawsReader: "nothing published", not "broken".
     *
     * @return array<string, Closure(): LotteryDrawsReader>
     */
    private function readerFactories(Application $app): array
    {
        $factories = [];

        foreach (DrawsStateAssembler::ORDER as $key) {
            $lottery = (array) config("draws_results.lotteries.{$key}", []);

            if (($lottery['enabled'] ?? true) !== true) {
                $factories[$key] = static fn (): LotteryDrawsReader => new EmptyDrawsReader($key);

                continue;
            }

            $factories[$key] = match ($key) {
                'glo' => static fn (): LotteryDrawsReader => $app->make(GloDrawsReader::class),
                'pcso' => static fn (): LotteryDrawsReader => $app->make(PcsoDrawsReader::class),
                default => $this->digitGameFactory($app, $key, $lottery),
            };
        }

        return $factories;
    }

    /**
     * @param  array<string, mixed>  $lottery
     * @return Closure(): LotteryDrawsReader
     */
    private function digitGameFactory(Application $app, string $key, array $lottery): Closure
    {
        $code = trim((string) ($lottery['game_code'] ?? ''));

        if ($code === '') {
            return static fn (): LotteryDrawsReader => new EmptyDrawsReader($key);
        }

        $label = (string) ($lottery['label'] ?? strtoupper($key));

        return static fn (): LotteryDrawsReader => $app->make(DigitGameDrawsReader::class, [
            'key' => $key,
            'gameCode' => $code,
            'label' => $label,
        ]);
    }

    /**
     * The same shape for Results History: one lazy factory per lottery.
     *
     * @return array<string, Closure(): LotteryHistoryReader>
     */
    private function historyFactories(Application $app): array
    {
        $factories = [];

        foreach (DrawsStateAssembler::ORDER as $key) {
            $lottery = (array) config("draws_results.lotteries.{$key}", []);

            if (($lottery['enabled'] ?? true) !== true) {
                $factories[$key] = static fn (): LotteryHistoryReader => new EmptyHistoryReader($key);

                continue;
            }

            $factories[$key] = match ($key) {
                'glo' => static fn (): LotteryHistoryReader => $app->make(GloHistoryReader::class),
                'pcso' => static fn (): LotteryHistoryReader => $app->make(PcsoHistoryReader::class),
                default => $this->digitGameHistoryFactory($app, $key, $lottery),
            };
        }

        return $factories;
    }

    /**
     * @param  array<string, mixed>  $lottery
     * @return Closure(): LotteryHistoryReader
     */
    private function digitGameHistoryFactory(Application $app, string $key, array $lottery): Closure
    {
        $code = trim((string) ($lottery['game_code'] ?? ''));

        if ($code === '') {
            return static fn (): LotteryHistoryReader => new EmptyHistoryReader($key);
        }

        return static fn (): LotteryHistoryReader => $app->make(DigitGameHistoryReader::class, [
            'key' => $key,
            'gameCode' => $code,
        ]);
    }
}
