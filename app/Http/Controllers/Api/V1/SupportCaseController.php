<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Support\CreateSupportCaseRequest;
use App\Http\Requests\Support\ReplySupportCaseRequest;
use App\Http\Resources\SupportCaseResource;
use App\Http\Responses\ApiResponse;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Support\SupportCaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PDOException;
use RuntimeException;

/**
 * Mobile-app JSON surface of the authenticated, owner-scoped support portal.
 *
 * The browser portal (SupportPortalController) is session-only Blade plus
 * redirects, so a token client cannot use it. Every read and write here goes
 * through the same SupportCaseService, which means ownership scoping, the
 * category/priority validation, the internal-note filter and the closed-case
 * rule are shared with the portal instead of being copied.
 *
 *  - The owner is always the authenticated member; there is no way to name
 *    another one.
 *  - A reference that does not exist and one that belongs to somebody else are
 *    indistinguishable (both 404), so references cannot be probed.
 *  - Internal staff notes never leave the service, and the resource filters
 *    them a second time.
 */
final class SupportCaseController
{
    public function __construct(
        private readonly SupportCaseService $cases,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        // SupportCaseService::listFor() returns list<SupportCase>; foreach also
        // accepts a Collection, should that ever change.
        $items = [];
        foreach ($this->cases->listFor($member) as $case) {
            $items[] = (new SupportCaseResource($case))->resolve($request);
        }

        return ApiResponse::success([
            'items' => $items,
            'total' => count($items),
        ], 'Support cases retrieved.');
    }

    public function store(CreateSupportCaseRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $case = $this->cases->create($member, $request->validated());

        return ApiResponse::success(
            ['case' => $this->caseWithThread($case, $request)],
            'Support case created.',
            201,
        );
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $case = $this->findOwned($member, $reference);

        if ($case === null) {
            return $this->notFound();
        }

        return ApiResponse::success(
            ['case' => $this->caseWithThread($case, $request)],
            'Support case retrieved.',
        );
    }

    public function reply(ReplySupportCaseRequest $request, string $reference): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $case = $this->findOwned($member, $reference);

        if ($case === null) {
            return $this->notFound();
        }

        if (! SupportCaseResource::isReplyable($case)) {
            return $this->closed();
        }

        try {
            $updated = $this->cases->reply($member, $reference, (string) $request->validated('body'));
        } catch (RuntimeException $exception) {
            // The case was closed (or removed) between the check above and the
            // write. A database failure is NOT that: it must keep surfacing as
            // a server error instead of being reported as a closed case.
            if ($exception instanceof PDOException) {
                throw $exception;
            }

            return $this->closed();
        }

        return ApiResponse::success(
            ['case' => $this->caseWithThread($updated, $request)],
            'Support reply sent.',
            201,
        );
    }

    /**
     * Resolves a case together with its message thread.
     *
     * SupportCaseService already hands back the thread (member-visible messages
     * only, oldest first) from findForOwner(), create() and reply(), so nothing
     * is reloaded here: a reload would pull the staff-only notes into memory just
     * to filter them out again. loadMissing() is a no-op for those three and only
     * a safety net should a future service method return a case without its
     * thread, because the resource otherwise renders an empty thread silently.
     *
     * @return array<string, mixed>
     */
    private function caseWithThread(SupportCase $case, Request $request): array
    {
        $case->loadMissing('messages');

        return (new SupportCaseResource($case))->withMessages()->resolve($request);
    }

    /**
     * The service signals "not yours / not there" with a RuntimeException.
     * PDOException is a RuntimeException too, so it is rethrown: an outage
     * must never read as a 404.
     */
    private function findOwned(User $member, string $reference): ?SupportCase
    {
        try {
            return $this->cases->findForOwner($member, $reference);
        } catch (RuntimeException $exception) {
            if ($exception instanceof PDOException) {
                throw $exception;
            }

            return null;
        }
    }

    private function notFound(): JsonResponse
    {
        return ApiResponse::error('support_case_not_found', 'Support case not found.', 404);
    }

    private function closed(): JsonResponse
    {
        return ApiResponse::error(
            'support_case_closed',
            'This support case is closed and cannot receive further replies.',
            409,
        );
    }
}
