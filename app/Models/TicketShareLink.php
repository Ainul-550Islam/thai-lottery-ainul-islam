<?php

declare(strict_types=1);

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A public, read-only share link for ONE ticket of a player. The token is 256 random bits (43 URL-safe characters) and is the only
 * thing that opens the link; it is hidden from serialisation. "Live" = not revoked and not expired.
 *
 * @property int $id
 * @property int $user_id
 * @property int $ticket_id
 * @property string $token
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon|null $revoked_at
 * @property \Illuminate\Support\Carbon|null $last_viewed_at
 * @property int $views
 */
class TicketShareLink extends Model
{
    protected $table = 'ticket_share_links';

    protected $fillable = ['user_id', 'ticket_id', 'token', 'expires_at', 'revoked_at'];

    protected $hidden = ['token'];

    protected $casts = [
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'last_viewed_at' => 'datetime',
        'views' => 'integer',
    ];

    /**
     * @param  Builder<TicketShareLink>  $query
     * @return Builder<TicketShareLink>
     */
    public function scopeLive(Builder $query, ?DateTimeInterface $now = null): Builder
    {
        $now ??= now();

        return $query->whereNull('ticket_share_links.revoked_at')
            ->where(static function (Builder $live) use ($now): void {
                $live->whereNull('ticket_share_links.expires_at')->orWhere('ticket_share_links.expires_at', '>', $now);
            });
    }
}
