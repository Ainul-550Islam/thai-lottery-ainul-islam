<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SupportMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of a support CASE thread, from the member's point of view.
 *
 * Not to be confused with App\Http\Resources\SupportMessageResource, which
 * already exists and serialises a live-chat ChatMessage for
 * SupportConversationController. This class serialises SupportMessage, the
 * messages of a support case, and is named for it so the two can never be
 * mistaken for one another (or overwritten by one another).
 *
 * The sender id is hidden on the model and is never exposed. The only thing the
 * app learns is which side wrote the line: "member" (the case owner) or
 * "support" (anyone else, including system messages).
 *
 * @mixin SupportMessage
 */
final class SupportCaseMessageResource extends JsonResource
{
    private int $ownerId = 0;

    public function forOwner(int $ownerId): self
    {
        $this->ownerId = $ownerId;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var SupportMessage $message */
        $message = $this->resource;

        $senderId = $message->sender_user_id === null ? null : (int) $message->sender_user_id;

        return [
            'from' => $senderId !== null && $senderId === $this->ownerId ? 'member' : 'support',
            'body' => (string) $message->body,
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }
}
