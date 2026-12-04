<?php

declare(strict_types=1);

namespace App\View\Composers;

use App\Services\DrawsResults\DrawsResultsStateService;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;
use Throwable;

/**
 * Gives the overview page content (player.draws-gold, drawsPage = overview) its
 * real-data state wherever it is included.
 *
 * WHY A COMPOSER AND NOT A QUERY IN THE BLADE FILE
 * The page content is a partial that the player's own wrapper includes. Reading
 * data in a Blade file is the wrong place for it, and editing the wrapper's
 * controller is the wrong dependency; a view composer is the standard seam. It
 * only FILLS GAPS: a controller that already passed `state` (the separate
 * /draws-results page does) is left alone, so nothing is read twice.
 *
 * If reading fails the partial receives null and renders its honest empty state;
 * the browser then tries the JSON endpoint instead of the page failing.
 */
final class DrawsResultsComposer
{
    public function __construct(private readonly DrawsResultsStateService $state) {}

    public function compose(View $view): void
    {
        $data = $view->getData();

        // The history and draw-detail pages bring their own data (and need no state).
        if (in_array($data['drawsPage'] ?? 'overview', ['history', 'game-draw'], true)) {
            return;
        }

        if (! isset($data['state']) || ! is_array($data['state'])) {
            try {
                $view->with('state', $this->state->state());
            } catch (Throwable $e) {
                report($e);
                $view->with('state', null);
            }
        }

        if (! array_key_exists('stateEndpoint', $data)) {
            $view->with(
                'stateEndpoint',
                Route::has('player.draws-results.state') ? route('player.draws-results.state') : null,
            );
        }

        if (! array_key_exists('statePoll', $data)) {
            $view->with('statePoll', (int) config('draws_results.poll_seconds', 30));
        }
    }
}
