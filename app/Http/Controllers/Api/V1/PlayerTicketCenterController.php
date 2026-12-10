<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\PlayerTicketCenterIndexRequest;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\Player\TicketCenter\PlayerTicketCenterService;
use App\Services\Player\TicketCenter\TicketCenterCsv;
use App\Services\Player\TicketCenter\TicketCenterRange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * My Tickets Center read API (owner-scoped, read-only).
 *
 *   GET /api/v1/player/tickets            api.v1.player.tickets        list / stats for one tab
 *   GET /api/v1/player/tickets/export     api.v1.player.tickets.export CSV of the caller's tickets (same tab/range/q as the list)
 *   GET /api/v1/player/tickets/{ticket}   api.v1.player.tickets.show   one ticket, by ticket_number
 *
 * The export route MUST be registered before the {ticket} route: that route's pattern also matches the word "export".
 *
 * The success body is the bare TicketCenterState object (not the ApiResponse envelope) because that is
 * the contract of resources/js/gold-tickets.js, exactly as gold-dashboard.js reads its own state.
 * Failures use the ApiResponse error envelope, like every other v1 endpoint.
 *
 * A ticket that is not the caller's answers 404, identical to one that does not exist, so a ticket
 * number cannot be probed.
 */
final class PlayerTicketCenterController
{
    private readonly PlayerTicketCenterService $center;

    public function __construct()
    {
        $this->center = PlayerTicketCenterService::wired();
    }

    public function index(PlayerTicketCenterIndexRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        return new JsonResponse($this->center->index(
            user: $user,
            tab: (string) ($validated['tab'] ?? PlayerTicketCenterService::TAB_PURCHASED),
            range: TicketCenterRange::from($validated['range'] ?? null),
            page: (int) ($validated['page'] ?? 1),
            perPage: (int) ($validated['per_page'] ?? PlayerTicketCenterService::DEFAULT_PER_PAGE),
            search: $validated['q'] ?? null,
        ));
    }

    /**
     * "Download Tickets": the caller's own tickets of the current tab / range / search as a CSV, newest first, at most
     * PlayerTicketCenterService::EXPORT_MAX rows. X-Export-Truncated is 1 when more existed. The rows come from the same
     * query as the list, so the file can never disagree with the screen, and only the caller's tickets can be in it.
     */
    public function export(PlayerTicketCenterIndexRequest $request): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $tab = (string) ($validated['tab'] ?? PlayerTicketCenterService::TAB_PURCHASED);
        $tab = $tab === PlayerTicketCenterService::TAB_VERIFICATION ? PlayerTicketCenterService::TAB_PURCHASED : $tab;
        $range = TicketCenterRange::from($validated['range'] ?? null);

        $export = $this->center->exportRows($user, $tab, $range, $validated['q'] ?? null);

        return response()->streamDownload(
            static function () use ($export): void {
                foreach (TicketCenterCsv::document($export['rows']) as $chunk) {
                    echo $chunk;
                }
            },
            sprintf('my-tickets-%s-%s-%s.csv', $tab, $range->key, now()->format('Ymd')),
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
                'X-Export-Truncated' => $export['truncated'] ? '1' : '0',
                'X-Export-Limit' => (string) PlayerTicketCenterService::EXPORT_MAX,
            ],
        );
    }

    public function show(Request $request, string $ticket): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // The page forwards ?range= (and ?tab=, which this endpoint has no use for).
        $validated = $request->validate(['range' => ['nullable', 'string']]);

        $state = $this->center->show($user, $ticket, TicketCenterRange::from($validated['range'] ?? null));

        if ($state === null) {
            return ApiResponse::error('resource_not_found', 'The requested resource was not found.', 404);
        }

        return new JsonResponse($state);
    }
}
