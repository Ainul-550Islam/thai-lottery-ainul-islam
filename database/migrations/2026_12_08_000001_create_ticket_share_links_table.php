<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Public, read-only share links for a player's tickets. A NEW table: the existing ticket_shares table is left exactly as it is
 * (the ticket list reads both). No foreign keys on purpose: the id types of users / tickets are not visible to this migration, and a
 * link whose ticket was deleted simply stops resolving.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_share_links', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('ticket_id');
            $table->string('token', 64)->unique();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_viewed_at')->nullable();
            $table->unsignedInteger('views')->default(0);
            $table->timestamps();
            $table->index(['user_id', 'ticket_id', 'revoked_at'], 'tsl_owner_ticket_live');
            $table->index(['user_id', 'created_at'], 'tsl_owner_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_share_links');
    }
};
