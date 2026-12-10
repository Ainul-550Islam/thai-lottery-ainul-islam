<?php

declare(strict_types=1);

namespace App\Http\Controllers\Player;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Services\Player\TicketCenter\TicketPdfService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /tickets/{ticket}/download (player.tickets.download): the PDF copy of one of the caller's own tickets.
 * A ticket that is not the caller's answers 404, identical to one that does not exist (same rule as the API).
 */
final class TicketDownloadController extends Controller
{
    public function __construct(private readonly TicketPdfService $pdf)
    {
    }

    public function __invoke(Request $request, string $ticket): Response
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $userId = (int) $user->getKey();

        $row = Ticket::query()
            ->where('user_id', $userId)
            ->where('ticket_number', $ticket)
            ->with(['draw', 'bets' => static fn ($bets) => $bets->where('user_id', $userId)->with('items')])
            ->first();
        abort_if($row === null, 404);

        $file = $this->pdf->render($row);

        return response($file['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
