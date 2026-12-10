<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * "Saved Tickets": a player's bookmarks on their own tickets. A NEW table (the existing glo_saved_tickets stays as it is; the ticket
 * list reads both). One row per player and ticket. No foreign keys on purpose (see the share links migration).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_saves', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('ticket_id');
            $table->timestamps();
            $table->unique(['user_id', 'ticket_id'], 'ticket_saves_owner_ticket_unique');
            $table->index('ticket_id', 'ticket_saves_ticket');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_saves');
    }
};
