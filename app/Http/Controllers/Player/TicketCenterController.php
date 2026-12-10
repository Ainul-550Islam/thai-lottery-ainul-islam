<?php

declare(strict_types=1);

namespace App\Http\Controllers\Player;

use App\Http\Controllers\Controller;
use App\Services\Player\Shell\ShellViewData;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;

/**
 * My Tickets Center pages. Each tab is its own page.
 *
 * The pages are thin shells: resources/js/gold-tickets.js fills them from the read API
 * (App\Http\Controllers\Api\V1\PlayerTicketCenterController): api.v1.player.tickets for a tab and
 * api.v1.player.tickets.show for one ticket. This controller invents no data; if the API call fails the page
 * shows its error banner, never placeholder tickets. The only thing it passes is the sidebar promo, and that is
 * null unless the operator configured a real campaign (config/promotions.php).
 */
final class TicketCenterController extends Controller
{
    public function index(): View
    {
        return view('player.tickets.index', ['promo' => ShellViewData::promo()]);
    }

    public function saved(): View
    {
        return view('player.tickets.saved', ['promo' => ShellViewData::promo()]);
    }

    public function shared(): View
    {
        return view('player.tickets.shared', ['promo' => ShellViewData::promo()]);
    }

    public function history(): View
    {
        return view('player.tickets.history', ['promo' => ShellViewData::promo()]);
    }

    public function verification(): View
    {
        return view('player.tickets.verification', ['promo' => ShellViewData::promo()]);
    }

    public function show(string $ticket): View
    {
        return view('player.tickets.show', [
            'promo' => ShellViewData::promo(),
            'endpoint' => Route::has('api.v1.player.tickets.show')
                ? route('api.v1.player.tickets.show', ['ticket' => $ticket])
                : '',
        ]);
    }
}
