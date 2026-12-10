<?php
require __DIR__.'/lib.php';
use App\Models\{Bet, BetItem, Draw, Ticket, User};
$u = User::factory()->create(); $draw = Draw::factory()->create();
$t = Ticket::factory()->create(['user_id' => $u->id, 'draw_id' => $draw->id, 'total_amount' => '80.00']);
$b = Bet::factory()->create(['user_id' => $u->id, 'draw_id' => $draw->id, 'ticket_id' => $t->id, 'stake_amount' => '80.00']);
BetItem::factory()->create(['bet_id' => $b->id, 'number' => '123456', 'amount' => '80.00']);
$row = Ticket::query()->where('user_id', $u->id)->where('ticket_number', $t->ticket_number)->with(['draw', 'bets' => fn ($q) => $q->where('user_id', $u->id)->with('items')])->first();
try {
    $file = app(\App\Services\Player\TicketCenter\TicketPdfService::class)->render($row);
    file_put_contents('/tmp/ticket.pdf', $file['bytes']);
    check('PDF is produced by the real service', str_starts_with($file['bytes'], '%PDF-') && strlen($file['bytes']) > 3000, $file['filename'].' '.strlen($file['bytes']).' bytes');
    file_put_contents('/tmp/ticket_meta.json', json_encode(['number' => $t->ticket_number, 'draw_id' => $draw->id]));
} catch (\Throwable $e) { check('PDF is produced by the real service', false, get_class($e).': '.substr($e->getMessage(), 0, 200)); }
summary();
