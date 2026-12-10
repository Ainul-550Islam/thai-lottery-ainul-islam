<?php
require __DIR__.'/lib.php';

use App\Models\{Bet, BetItem, Draw, Ticket, User};
use App\Services\Ticket\TicketQrVerificationService;
use App\DTOs\Ticket\TicketQrVerificationData;

$u = User::factory()->create();
$o = User::factory()->create();
$tok = $u->createToken('t')->plainTextToken;
$tokO = $o->createToken('t')->plainTextToken;

$draw = Draw::factory()->create();
$t1 = Ticket::factory()->create(['user_id' => $u->id, 'draw_id' => $draw->id, 'total_amount' => '80.00', 'currency' => 'THB']);
$b1 = Bet::factory()->create(['user_id' => $u->id, 'draw_id' => $draw->id, 'ticket_id' => $t1->id, 'stake_amount' => '80.00']);
BetItem::factory()->create(['bet_id' => $b1->id, 'number' => '007', 'amount' => '80.00']);
$tOther = Ticket::factory()->create(['user_id' => $o->id, 'draw_id' => $draw->id, 'total_amount' => '40.00']);
echo "ticket status={$t1->status?->value} number={$t1->ticket_number} draw status={$draw->status?->value}\n";

// ---- My Tickets API through the real kernel + Sanctum ----
$r = api('GET', '/api/v1/player/tickets?tab=purchased&range=all', null, $tok);
check('tickets list: 200 with a bearer token', $r['status'] === 200, 'status '.$r['status'].' '.substr($r['body'], 0, 160));
$list = $r['json']['tickets'] ?? $r['json']['data']['tickets'] ?? null;
check('tickets list: contains my ticket, not the other player\'s', is_array($list) && count($list) === 1 && ($list[0]['id'] ?? null) === $t1->ticket_number, json_encode(array_map(fn ($x) => $x['id'] ?? null, $list ?? [])));
$row = $list[0] ?? [];
check('ticket row: price is a decimal string 80.00', ($row['price'] ?? null) === '80.00', (string) ($row['price'] ?? 'null'));
check('ticket row: has downloadUrl pointing at player.tickets.download', isset($row['downloadUrl']) && str_contains($row['downloadUrl'], '/tickets/'.rawurlencode($t1->ticket_number).'/download') || str_contains((string) ($row['downloadUrl'] ?? ''), '/download'), (string) ($row['downloadUrl'] ?? 'missing'));
check('ticket row: has qr (JSON string)', isset($row['qr']) && is_string($row['qr']) && is_array(json_decode($row['qr'], true)), substr((string) ($row['qr'] ?? 'missing'), 0, 120));
$r2 = api('GET', '/api/v1/player/tickets?tab=purchased&range=all', null, null);
check('tickets list: 401 without a token', $r2['status'] === 401, 'status '.$r2['status']);
$r3 = api('GET', '/api/v1/player/tickets/'.rawurlencode($tOther->ticket_number), null, $tok);
check('foreign ticket answers 404 (same as unknown)', $r3['status'] === 404, 'status '.$r3['status']);
$r4 = api('GET', '/api/v1/player/tickets/'.rawurlencode($t1->ticket_number), null, $tok);
$hasQr = false; $hasDl = false; array_walk_recursive($r4['json'], function ($v, $k) use (&$hasQr, &$hasDl) { if ($k === 'qr') $hasQr = true; if ($k === 'downloadUrl') $hasDl = true; });
check('ticket detail: 200 and carries qr + downloadUrl', $r4['status'] === 200 && $hasQr && $hasDl, 'status '.$r4['status'].' qr='.var_export($hasQr, true).' dl='.var_export($hasDl, true));

// ---- QR round trip: the QR the page shows must verify, exactly once ----
$qr = json_decode((string) ($row['qr'] ?? '{}'), true) ?: [];
$svc = app(TicketQrVerificationService::class);
try {
    $data = TicketQrVerificationData::fromPayload(ticketReference: (string) $qr['ticket_reference'], fingerprint: (string) $qr['fingerprint'], nonce: (string) $qr['nonce'], drawId: (int) $qr['draw_id'], ticketProductId: $qr['ticket_product_id'] ?? null, expiresAt: $qr['expires_at'] ?? null);
    $out = $svc->verify($data);
    check('QR from the page verifies (first use)', true, json_encode(array_intersect_key($out, array_flip(['status', 'ticket_reference']))));
    try { $svc->verify($data); check('QR second use is refused (nonce spent)', false, 'accepted twice'); }
    catch (\Throwable $e) { check('QR second use is refused (nonce spent)', true, class_basename($e).': '.substr($e->getMessage(), 0, 80)); }
} catch (\Throwable $e) { check('QR from the page verifies (first use)', false, class_basename($e).': '.$e->getMessage()); }

// a cancelled ticket must not get a QR
$tc = Ticket::factory()->create(['user_id' => $u->id, 'draw_id' => $draw->id, 'status' => 'cancelled', 'cancelled_at' => now()]);
$rc = api('GET', '/api/v1/player/tickets/'.rawurlencode($tc->ticket_number), null, $tok);
$cj = $rc['json'] ?? []; $ct = $cj['ticket'] ?? $cj['data']['ticket'] ?? $cj;
check('cancelled ticket: no qr is minted', $rc['status'] === 200 && ! isset($ct['qr']), 'status '.$rc['status'].' qr='.(isset($ct['qr']) ? 'present' : 'absent'));

// ---- dashboard endpoint ----
$d = api('GET', '/api/v1/player/dashboard', null, $tok);
check('api.v1.player.dashboard: 200', $d['status'] === 200, 'status '.$d['status'].' '.substr($d['body'], 0, 140));
$state = app(\App\Services\Player\Dashboard\PlayerDashboardStateService::class)->build($u)['state'];
$same = is_array($d['json']) && array_diff_key($d['json'], ['bettingClosesAt' => 1]) == json_decode(json_encode($state), true);
check('dashboard endpoint body == the state the page renders (same service)', $same);
check('dashboard endpoint: private, no-store', str_contains((string) $d['headers']->get('cache-control'), 'no-store'), (string) $d['headers']->get('cache-control'));
check('dashboard endpoint: 401 without a token', api('GET', '/api/v1/player/dashboard')['status'] === 401);

// ---- referral center + bank accounts (existing APIs the new page calls) ----
$rf = api('GET', '/api/v1/me/referral-center?page=1&per_page=20', null, $tok);
$pd = $rf['json']['data'] ?? $rf['json'];
check('referral-center: 200', $rf['status'] === 200, 'status '.$rf['status'].' '.substr($rf['body'], 0, 140));
foreach (['referral_code', 'referral_url', 'qr_payload', 'commission_rate_percent', 'currency', 'stats', 'earnings_30d', 'team'] as $k) {
    check("referral-center has key $k", is_array($pd) && array_key_exists($k, $pd));
}
check('referral-center: envelope is {data: ...} (what gold-referral.js unwraps)', isset($rf['json']['data']), implode(',', array_keys($rf['json'] ?? [])));
$bk = api('GET', '/api/v1/me/bank-accounts', null, $tok);
check('bank-accounts: 200 and items[]', $bk['status'] === 200 && is_array($bk['json']['data']['items'] ?? null), 'status '.$bk['status'].' '.substr($bk['body'], 0, 100));
$po = api('POST', '/api/v1/me/referral-center/payout-requests', ['amount' => '100.00'], $tok, ['X-Idempotency-Key' => 'rf-test-1', 'X-CSRF-TOKEN' => 'x']);
echo 'payout request (no balance) -> HTTP '.$po['status'].' '.substr($po['body'], 0, 220)."\n";
summary();
