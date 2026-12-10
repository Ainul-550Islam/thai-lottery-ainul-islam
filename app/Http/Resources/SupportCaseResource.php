<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SupportCase;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Member-facing shape of a support case.
 *
 * The model hides its numeric id, uuid and owner id, so the public reference is
 * the only handle the app ever sees. The message thread is opt-in
 * (withMessages()) because the list endpoint does not need it.
 *
 * @mixin SupportCase
 */
final class SupportCaseResource extends JsonResource
{
    /**
     * Statuses that no longer accept a member reply.
     *
     * This mirrors SupportCaseService::reply(), which refuses a reply on a
     * RESOLVED or a CLOSED case. It is repeated here (rather than asked of the
     * service) because the service has no side-effect-free "can reply" check and
     * this must be answerable while serialising. The app uses `can_reply` to decide
     * whether to show the reply box, so it must never promise what the service will
     * refuse; GapApiSmokeTest::test_can_reply_tells_the_truth_for_a_resolved_case
     * fails if the two ever drift apart.
     *
     * @var list<string>
     */
    private const NOT_REPLYABLE = [SupportCase::STATUS_RESOLVED, SupportCase::STATUS_CLOSED];

    private bool $includeMessages = false;

    /**
     * Single source of truth for "can the member still write to this case",
     * shared by the resource (can_reply) and the controller (409 on reply).
     */
    public static function isReplyable(SupportCase $case): bool
    {
        return ! in_array((string) $case->status, self::NOT_REPLYABLE, true);
    }

    public function withMessages(): self
    {
        $this->includeMessages = true;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var SupportCase $case */
        $case = $this->resource;

        $payload = [
            'reference' => (string) $case->public_reference,
            'category' => (string) $case->category,
            'priority' => (string) $case->priority,
            'status' => (string) $case->status,
            'subject' => (string) $case->subject,
            'can_reply' => self::isReplyable($case),
            'closed_at' => $case->closed_at?->toIso8601String(),
            'created_at' => $case->created_at?->toIso8601String(),
            'updated_at' => $case->updated_at?->toIso8601String(),
        ];

        if ($this->includeMessages) {
            $payload['messages'] = $this->messagePayloads($case, $request);
        }

        return $payload;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function messagePayloads(SupportCase $case, Request $request): array
    {
        if (! $case->relationLoaded('messages')) {
            return [];
        }

        // owner_user_id is a hidden attribute: hidden only affects serialisation,
        // direct access still works. It decides which side of the chat a line is.
        $ownerId = (int) $case->owner_user_id;
        $messages = [];

        foreach ($case->messages as $message) {
            // Staff-only notes never reach a member, even if a caller loaded
            // them by mistake.
            if ($message->internal) {
                continue;
            }

            $messages[] = (new SupportCaseMessageResource($message))->forOwner($ownerId)->resolve($request);
        }

        return $messages;
    }
}
