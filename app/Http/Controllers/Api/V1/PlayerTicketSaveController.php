<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\Player\TicketCenter\OwnedTicketLookup;
use App\Services\Player\TicketCenter\TicketSaveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Save ticket" on the ticket details page.
 *
 *   POST   /api/v1/player/tickets/{ticket}/save   api.v1.player.tickets.save     save (idempotent)
 *   DELETE /api/v1/player/tickets/{ticket}/save   api.v1.player.tickets.unsave   un-save (idempotent)
 *
 * {ticket} is the ticket_number. Only the caller's own tickets resolve; anything else is a 404, exactly like the details API.
 */
final class PlayerTicketSaveController extends Controller
{
    public function __construct(private readonly TicketSaveService $saves) {}

    public function store(Request $request, string $ticket): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $owned = OwnedTicketLookup::find($user, $ticket);

        if ($owned === null) {
            return ApiResponse::error('resource_not_found', 'The requested resource was not found.', 404);
        }

        $this->saves->save((int) $user->getKey(), (int) $owned->getKey());

        return new JsonResponse(['ticket' => $owned->ticket_number, 'saved' => true]);
    }

    public function destroy(Request $request, string $ticket): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $owned = OwnedTicketLookup::find($user, $ticket);

        if ($owned === null) {
            return ApiResponse::error('resource_not_found', 'The requested resource was not found.', 404);
        }

        $this->saves->unsave((int) $user->getKey(), (int) $owned->getKey());

        return new JsonResponse(['ticket' => $owned->ticket_number, 'saved' => false]);
    }
}
