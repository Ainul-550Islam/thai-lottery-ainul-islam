<?php

declare(strict_types=1);

namespace App\Http\Controllers\Player;

use App\Http\Controllers\Controller;
use App\Services\PlaceBet\PlaceBetPages;
use App\Support\PlaceBet\Games;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One Place Bet page per game and per game type:
 *
 *   /player/bet/{game}          the game's page (its first game type)
 *   /player/bet/{game}/{type}   one game type of the game: 2d, 3d, 3d-special, 4d ...
 *
 * GLO L6 is the game the existing `player.bet` route already serves with its own draw data, so its slugs redirect
 * there (`player.bet`, or `player.bet?type=<type>`). Every other game renders the same page from its own board
 * (provider, local preview or closed, see PlaceBetPages) - never with another game's draw.
 */
final class PlaceBetGameController extends Controller
{
    public function __construct(private readonly PlaceBetPages $pages) {}

    public function show(Request $request, string $game, ?string $type = null): View|RedirectResponse
    {
        $games = Games::all();

        if (! array_key_exists($game, $games)) {
            throw new NotFoundHttpException;
        }

        if ($game === Games::DEFAULT_SLUG) {
            return redirect()->route('player.bet', $type === null ? [] : ['type' => $type]);
        }

        $board = $this->pages->board($games[$game], $request);

        return view('player.bet', ['pb' => $this->pages->resolve($game, $type, $board, $request)]);
    }
}
