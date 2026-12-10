<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PlayerTicketShareRequest;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\Player\TicketCenter\OwnedTicketLookup;
use App\Services\Player\TicketCenter\TicketKeepState;
use App\Services\Player\TicketCenter\TicketShareLimitExceeded;
use App\Services\Player\TicketCenter\TicketShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Share ticket" on the ticket details page.
 *
 *   POST   /api/v1/player/tickets/{ticket}/share   api.v1.player.tickets.share     share: 201 with a new link, 200 with the live one
 *   DELETE /api/v1/player/tickets/{ticket}/share   api.v1.player.tickets.unshare   stop sharing (idempotent)
 *
 * {ticket} is the ticket_number. Only the caller's own tickets resolve (404 otherwise); a cancelled ticket cannot be shared (422).
 */
final class PlayerTicketShareController extends Controller
{
    public function __construct(private readonly TicketShareService $shares) {}

    public function store(PlayerTicketShareRequest $request, string $ticket): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $owned = OwnedTicketLookup::find($user, $ticket);

        if ($owned === null) {
            return ApiResponse::error('resource_not_found', 'The requested resource was not found.', 404);
        }

        if (OwnedTicketLookup::isCancelled($owned)) {
            return ApiResponse::error('ticket_not_shareable', 'A cancelled ticket cannot be shared.', 422);
        }

        try {
            $result = $this->shares->share((int) $user->getKey(), (int) $owned->getKey(), $request->validated('days'));
        } catch (TicketShareLimitExceeded) {
            return ApiResponse::error('share_limit_reached', 'Too many new share links today. Try again tomorrow.', 429);
        }

        return new JsonResponse(
            ['ticket' => $owned->ticket_number, 'share' => TicketKeepState::shareArray($result['link'])],
            $result['created'] ? 201 : 200,
        );
    }

    public function destroy(Request $request, string $ticket): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $owned = OwnedTicketLookup::find($user, $ticket);

        if ($owned === null) {
            return ApiResponse::error('resource_not_found', 'The requested resource was not found.', 404);
        }

        $revoked = $this->shares->revoke((int) $user->getKey(), (int) $owned->getKey());

        return new JsonResponse(['ticket' => $owned->ticket_number, 'share' => null, 'revoked' => $revoked]);
    }
}
