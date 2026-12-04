<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Services\DrawsResults\DrawsHistoryService;
use App\Services\DrawsResults\History\HistoryLimits;
use App\Services\DrawsResults\History\HistoryQuery;
use App\Services\DrawsResults\History\HistoryUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

/**
 * GET /draws-results/history (player.draws-results.history): Results History for all
 * four lotteries - what "Results History", "View All", "View Calendar" and "Past
 * Results" on the Draws & Results page lead to.
 *
 * Until now those four controls went to the public /results page, which only knows
 * GLO. This page covers GLO L6, Speed 88, Lao-Hanoi 4D and PCSO 6D, by month, with
 * paging.
 *
 * A PERSON CAN OPEN THIS WITH ANY HAND-TYPED URL
 * So bad parameters are not an error page: each invalid field falls back to its
 * default and the page opens on what could be understood (the JSON endpoint is the
 * strict one). The first page of data is put in the page itself, so it paints without
 * a second request; paging then goes through the JSON endpoint.
 *
 * It renders the player's own wrapper (player.draws) like the overview, with
 * drawsPage = history, so it sits inside the player's own header, sidebar and footer.
 */
final class PlayerDrawsHistoryController
{
    public function __construct(private readonly DrawsHistoryService $history) {}

    public function show(Request $request): View
    {
        $limits = HistoryLimits::fromConfig(
            (array) config('draws_results.history', []),
            (string) config('draws_results.timezone', 'Asia/Bangkok'),
        );
        $now = CarbonImmutable::now();
        $input = $request->query();

        [$query, $errors] = HistoryQuery::parse($input, $limits, $now);

        if ($query === null) {
            // Keep what was valid, drop what was not.
            [$query] = HistoryQuery::parse(array_diff_key($input, $errors), $limits, $now);
        }

        // The defaults are also where the history window starts: the month arrows stop there.
        [$defaults] = HistoryQuery::parse([], $limits, $now);

        if ($query === null) {
            $query = $defaults;
        }

        try {
            $initial = $this->history->page($query)->toArray();
        } catch (HistoryUnavailable) {
            // The page opens with its own "temporarily unavailable" message and
            // retries through the JSON endpoint.
            $initial = null;
        }

        return view('player.draws', [
            'drawsPage' => 'history',
            'history' => $initial,
            'historyQuery' => $query->toArray(),
            'historyWindowFrom' => $defaults->from,
            'historyEndpoint' => route('player.draws-results.history.data'),
            'overviewUrl' => route('player.draws-results'),
            'timezone' => $limits->timezone,
            'draws' => new LengthAwarePaginator([], 0, 12),
            'openDraw' => null,
            'currentFilter' => 'all',
        ]);
    }
}
