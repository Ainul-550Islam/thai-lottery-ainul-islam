<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A player's bookmark on one of their own tickets (the "Saved Tickets" tab).
 *
 * @property int $id
 * @property int $user_id
 * @property int $ticket_id
 */
class TicketSave extends Model
{
    protected $table = 'ticket_saves';

    protected $fillable = ['user_id', 'ticket_id'];
}
