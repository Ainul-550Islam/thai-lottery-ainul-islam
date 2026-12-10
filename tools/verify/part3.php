<?php
require __DIR__.'/web.php';
use App\Models\{Bet, BetItem, Draw, Ticket, User};

$u = User::factory()->create(); $draw = Draw::factory()->create();
$t = Ticket::factory()->create(['user_id' => $u->id, 'draw_id' => $draw->id, 'total_amount' => '80.00']);
$b = Bet::factory()->create(['user_id' => $u->id, 'draw_id' => $draw->id, 'ticket_id' => $t->id, 'stake_amount' => '80.00']);
BetItem::factory()->create(['bet_id' => $b->id, 'number' => '654321', 'amount' => '80.00']);

check('real login (POST /login with CSRF) succeeds', login($u));
$r = web('GET', '/referral');
check('GET /referral renders for a logged-in player', $r['status'] === 200, 'status '.$r['status'].' '.($r['status'] !== 200 ? substr(strip_tags($r['body']), 0, 220) : ''));
foreach (['class="gd-main rf-main"', 'data-endpoint="http://localhost/api/v1/me/referral-center"', 'data-payout-endpoint="http://localhost/api/v1/me/referral-center/payout-requests"', 'data-banks-endpoint="http://localhost/api/v1/me/bank-accounts"', 'gold-referral.js', 'gold-referral.css', 'id="rf-payout"'] as $needle) {
    check("referral page contains $needle", str_contains($r['body'], $needle));
}
check('referral page: sidebar "Referral Program" links to /referral (not the agent portal)', (bool) preg_match('~href="http://localhost/referral"[^>]*>\s*(?:<[^>]+>\s*)*[^<]*Referral Program~s', $r['body']) || (str_contains($r['body'], 'Referral Program') && str_contains($r['body'], 'href="http://localhost/referral"')));
$csrf = csrfFrom($r['body']);
check('referral page carries the CSRF meta tag the JS reads', $csrf !== '');

$t1 = web('GET', '/tickets'); check('GET /tickets renders', $t1['status'] === 200, 'status '.$t1['status'].' '.($t1['status'] !== 200 ? substr(strip_tags($t1['body']), 0, 200) : ''));

// the page's own fetch pattern: session cookie + Referer, no bearer token
$a = web('GET', '/api/v1/me/referral-center?page=1&per_page=20', [], [], true);
check('session cookie authenticates the member API (what the page fetch relies on)', $a['status'] === 200, 'status '.$a['status'].' '.substr($a['body'], 0, 120));
$tk = web('GET', '/api/v1/player/tickets?tab=purchased&range=all', [], [], true);
check('session cookie authenticates the My Tickets API', $tk['status'] === 200, 'status '.$tk['status']);
$ds = web('GET', '/api/v1/player/dashboard', [], [], true);
check('session cookie authenticates api.v1.player.dashboard', $ds['status'] === 200, 'status '.$ds['status']);

// download through the real route
$dl = web('GET', '/tickets/'.rawurlencode($t->ticket_number).'/download');
check('GET /tickets/{n}/download returns a PDF attachment', $dl['status'] === 200 && str_contains($dl['type'], 'application/pdf') && str_starts_with($dl['body'], '%PDF-') && str_contains((string) $dl['res']->headers->get('Content-Disposition'), 'attachment'), 'status '.$dl['status'].' '.$dl['type']);
$o = User::factory()->create(); $to = Ticket::factory()->create(['user_id' => $o->id, 'draw_id' => $draw->id]);
$dl2 = web('GET', '/tickets/'.rawurlencode($to->ticket_number).'/download');
check('download of another player\'s ticket answers 404', $dl2['status'] === 404, 'status '.$dl2['status']);

// referral page POST with the page's own headers, before and after the 18+ attestation
$hdr = ['X-CSRF-TOKEN' => $csrf, 'X-Idempotency-Key' => 'rf-verify-1'];
$p1 = web('POST', '/api/v1/me/referral-center/payout-requests', ['amount' => '100.00'], $hdr, true);
echo 'payout POST (fresh player, no 18+ attestation) -> '.$p1['status'].' '.substr($p1['body'], 0, 160)."\n";
$nocsrf = web('POST', '/api/v1/me/referral-center/payout-requests', ['amount' => '100.00'], ['X-Idempotency-Key' => 'rf-verify-2'], true);
check('payout POST without the CSRF header is refused (419)', $nocsrf['status'] === 419, 'status '.$nocsrf['status']);

// logged-out access
$jarSave = $GLOBALS['jar']; $GLOBALS['jar'] = [];
$anon = web('GET', '/referral'); check('GET /referral logged out redirects to login', $anon['status'] === 302 && str_contains((string) $anon['loc'], '/login'), 'status '.$anon['status'].' '.$anon['loc']);
$anon2 = web('GET', '/tickets/'.rawurlencode($t->ticket_number).'/download'); check('download logged out redirects to login', $anon2['status'] === 302, 'status '.$anon2['status']);
summary();
