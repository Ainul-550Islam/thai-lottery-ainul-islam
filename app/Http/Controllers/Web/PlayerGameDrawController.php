<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Services\DrawsResults\GameDrawDetailService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

/**
 * GET /draws-results/games/{game}/{draw} (player.draws-results.game-draw): the page
 * of one published Speed 88 / Lao-Hanoi 4D draw.
 *
 * 404 unless the draw has a PUBLISHED result (see GameDrawDetailService): the page
 * can never confirm a result the public feed would not.
 */
final class PlayerGameDrawController
{
    public function __construct(private readonly GameDrawDetailService $details) {}

    public function show(string $game, string $draw): View
    {
        $detail = $this->details->find($game, $draw);

        abort_if($detail === null, 404);

        // Back to the month this draw belongs to (when its date is known).
        $params = ['lottery' => $game];

        if (preg_match('/^\d{4}-\d{2}/', (string) ($detail['date'] ?? '')) === 1) {
            $params['month'] = substr((string) $detail['date'], 0, 7);
        }

        return view('player.draws', [
            'drawsPage' => 'game-draw',
            'detail' => $detail,
            'historyUrl' => route('player.draws-results.history', $params),
            'overviewUrl' => route('player.draws-results'),
            'draws' => new LengthAwarePaginator([], 0, 12),
            'openDraw' => null,
            'currentFilter' => 'all',
        ]);
    }
}
