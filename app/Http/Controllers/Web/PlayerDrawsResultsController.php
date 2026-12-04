<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Services\DrawsResults\DrawsResultsStateService;
use App\Services\DrawsResults\DrawsStateAssembler;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;
use Throwable;

/**
 * The separate "Draws & Results" page: GET /draws-results (player.draws-results).
 *
 * WHY A SEPARATE CONTROLLER AND ROUTE
 * PlayerWebController::draws() is the legacy page and stays exactly as it is. This
 * controller renders the SAME wrapper view (player.draws, which already carries
 * the player's own header, sidebar and footer and includes the page content), but
 * hands it the real-data state explicitly, so the page can be opened, tested and
 * compared beside the old one at its own URL. Pointing /draws at this controller
 * later is a one-line routes change (see INSTALL.md); nothing here depends on it.
 *
 * It renders the wrapper rather than a copy of it because the wrapper's layout is
 * the player's own and a second copy would drift from it.
 *
 * The three legacy variables the old controller passed ($draws, $openDraw,
 * $currentFilter) are still supplied, empty, so a wrapper that still reads them
 * cannot fail on a missing variable.
 */
final class PlayerDrawsResultsController
{
    public function __construct(
        private readonly DrawsResultsStateService $state,
        private readonly DrawsStateAssembler $assembler,
    ) {}

    public function show(): View
    {
        try {
            $state = $this->state->state();
        } catch (Throwable $e) {
            report($e);

            // Every lottery "unavailable" - an honest page, not a 500.
            $now = CarbonImmutable::now();
            $state = $this->assembler->assemble([], null, $now, (string) config('draws_results.timezone', 'Asia/Bangkok'));
            $state['serverNow'] = $now->toIso8601String();
        }

        return view('player.draws', [
            'state' => $state,
            'stateEndpoint' => route('player.draws-results.state'),
            'statePoll' => (int) config('draws_results.poll_seconds', 30),
            'draws' => new LengthAwarePaginator([], 0, 12),
            'openDraw' => null,
            'currentFilter' => 'all',
        ]);
    }
}
