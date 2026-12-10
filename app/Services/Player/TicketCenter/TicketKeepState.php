<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

use App\Models\TicketSave;
use App\Models\TicketShareLink;
use DateTimeImmutable;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * The Save / Share state of one ticket for its owner, as the ticket details API sends it: {saved: bool, share: {url, expiresAt, createdAt}|null}.
 * ready() tells the ticket list and details whether the add-on's tables exist, so a half-installed add-on never breaks them.
 */
final class TicketKeepState
{
    public static function ready(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('ticket_saves') && Schema::hasTable('ticket_share_links');
    }

    /**
     * @return array{saved: bool, share: array{url: string, expiresAt: ?string, createdAt: ?string}|null}
     */
    public static function for(int $userId, int $ticketId, ?DateTimeImmutable $now = null): array
    {
        $link = (new TicketShareService())->liveLink($userId, $ticketId, $now);

        return [
            'saved' => (new TicketSaveService())->isSaved($userId, $ticketId),
            'share' => $link === null || ! Route::has('shared.ticket.show') ? null : self::shareArray($link),
        ];
    }

    /** @return array{url: string, expiresAt: ?string, createdAt: ?string} */
    public static function shareArray(TicketShareLink $link): array
    {
        return [
            'url' => route('shared.ticket.show', ['token' => $link->token]),
            'expiresAt' => $link->expires_at?->toIso8601String(),
            'createdAt' => $link->created_at?->toIso8601String(),
        ];
    }
}
