<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Services\Player\TicketCenter\SharedTicketPresenter;
use App\Services\Player\TicketCenter\TicketShareService;
use Carbon\Carbon;
use Illuminate\Http\Response;
use Throwable;

/**
 * GET /s/{token}  (shared.ticket.show): the PUBLIC, read-only page a share link opens. No login. It never reveals who owns the ticket, the
 * price, the prize amount, the ticket id or the QR code (see SharedTicketPresenter). An unknown, malformed, revoked, expired or orphaned
 * link all answer with the same 404 page, so a link cannot be probed. The page is not cached, not indexed and sends no referrer.
 */
final class SharedTicketController extends Controller
{
    private const HEADERS = [
        'X-Robots-Tag' => 'noindex, nofollow',
        'Cache-Control' => 'no-store, private',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    private const STATUS = ['valid' => 'Valid', 'winning' => 'Winning', 'not_winning' => 'Not Winning', 'pending' => 'Pending', 'cancelled' => 'Cancelled'];

    public function show(string $token, SharedTicketPresenter $presenter, TicketShareService $shares): Response
    {
        $link = $shares->linkFor($token);
        $shared = $link === null ? null : $presenter->present($link);

        if ($link === null || $shared === null) {
            return response()->view('shared.gone', [], 404, self::HEADERS);
        }

        $shares->recordView($link);

        $shared['drawLabel'] = self::drawLabel($shared['drawAt']);
        $shared['statusLabel'] = self::STATUS[$shared['status']] ?? $shared['status'];

        return response()->view('shared.ticket', ['shared' => $shared, 'expiresLabel' => $link->expires_at?->timezone('Asia/Bangkok')->format('M d, Y')], 200, self::HEADERS);
    }

    private static function drawLabel(?string $drawAt): ?string
    {
        if ($drawAt === null || $drawAt === '') {
            return null;
        }

        try {
            return Carbon::parse($drawAt)->timezone('Asia/Bangkok')->format('M d, Y').' ('.Carbon::parse($drawAt)->timezone('Asia/Bangkok')->format('H:i').')';
        } catch (Throwable) {
            return null;
        }
    }
}
