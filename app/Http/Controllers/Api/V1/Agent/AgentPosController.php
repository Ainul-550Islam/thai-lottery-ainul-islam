<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Agent;

use App\Http\Controllers\Controller;
use App\Http\Requests\Agent\IssuePosTicketRequest;
use App\Http\Responses\ApiResponse;
use App\Http\Support\BetPurchaseErrorMapper;
use App\Services\Agent\AgentPosTicketIssuanceService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AgentPosController extends Controller
{
    public function __construct(
        private readonly AgentPosTicketIssuanceService $posService,
        private readonly BetPurchaseErrorMapper $errors,
    ) {}

    public function issue(IssuePosTicketRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::error('unauthenticated', 'Authentication is required.', Response::HTTP_UNAUTHORIZED);
        }

        $agentId = trim((string) $request->input('agent_id'));

        try {
            $result = $this->posService->issuePosTickets(
                actorUserId: (int) $user->getAuthIdentifier(),
                agentId: $agentId === '' ? null : $agentId,
                drawId: (string) $request->input('draw_id'),
                entries: (array) $request->input('entries'),
                idempotencyKey: (string) $request->input('idempotency_key'),
                clientIp: (string) $request->ip(),
            );
        } catch (AuthorizationException) {
            return ApiResponse::error('pos_agent_forbidden', 'You may not issue tickets for this agent account.', Response::HTTP_FORBIDDEN);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error('pos_invalid_sale', $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (Throwable $e) {
            $mapped = $this->errors->map($e);

            return ApiResponse::error($mapped['code'], $mapped['message'], $mapped['status'], $mapped['details']);
        }

        // Every item refused: nothing was sold and nothing was charged.
        if ($result['entries_count'] === 0) {
            return ApiResponse::error(
                'pos_no_tickets_issued',
                'No ticket could be issued for this sale.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['refusals' => $result['refusals']],
            );
        }

        return ApiResponse::success(
            data: $result,
            message: 'Lottery tickets issued successfully via POS.',
            status: Response::HTTP_CREATED,
        );
    }
}
