<?php
// GLO printed tickets in My Tickets: merged list, statuses, stats, detail, access control.
require __DIR__.'/lib.php';
use App\Models\{Draw, DrawResult, GloTicket, Ticket, User};
use App\Services\Player\TicketCenter\{GloTicketRows, PlayerTicketCenterService, TicketCenterRange};
use App\Services\Lottery\{GloN3TicketChecker, GloPublicResultService};
use Illuminate\Support\Facades\DB;

$u = User::factory()->create(); $tok = $u->createToken('t')->plainTextToken; $o = User::factory()->create();
$mkDraw = fn (string $status, $when) => Draw::factory()->create(['status' => $status, 'scheduled_at' => $when]);
$dOpen = $mkDraw('open', now()->addDay()); $dCancel = $mkDraw('cancelled', now()->subDays(3)); $dDone = $mkDraw('completed', now()->subDays(4)); $dDone2 = $mkDraw('completed', now()->subDays(5));
DrawResult::create(['draw_id' => $dDone->id, 'winning_number' => '111111', 'first_prize' => '111111']);
DrawResult::create(['draw_id' => $dDone2->id, 'winning_number' => '222222', 'first_prize' => '222222']); // unverified for real; the stubbed checker decides its source state below // a result exists but has NO verified provenance
$glo = function (Draw $d, string $number, string $product, $when, ?User $owner = null) use ($u) {
    $t = new GloTicket(['draw_id' => $d->id, 'product' => $product, 'ticket_number' => $number, 'set_series' => '7', 'owner_user_id' => ($owner ?? $u)->id, 'price' => '80.00', 'currency' => 'THB', 'status' => 'purchased']);
    $t->created_at = $when; $t->updated_at = $when; $t->save(); return $t->fresh();
};
$op1 = Ticket::factory()->create(['user_id' => $u->id, 'draw_id' => $dOpen->id, 'total_amount' => '80.00', 'issued_at' => now()->subDays(1)->subHours(1)]);
$op2 = Ticket::factory()->create(['user_id' => $u->id, 'draw_id' => $dOpen->id, 'total_amount' => '40.00', 'issued_at' => now()->subDays(3)->subHours(1)]);
$gOpen = $glo($dOpen, '100001', 'l6', now()->subDays(2)); $gCancel = $glo($dCancel, '100002', 'l6', now()->subDays(4)); $gPend = $glo($dDone, '100003', 'l6', now()->subDays(5));
$gWin = $glo($dDone2, '222222', 'l6', now()->subDays(6)); $gLose = $glo($dDone2, '333333', 'l6', now()->subDays(7)); $gN3 = $glo($dDone2, '123', 'n3', now()->subDays(8));
$gOther = $glo($dOpen, '999999', 'l6', now()->subDays(2), $o);
echo "references: {$gOpen->ticket_reference} | {$gN3->ticket_reference}\n";

// ---- real wiring over HTTP: only the real services decide (no result here has verified provenance) ----
$r = api('GET', '/api/v1/player/tickets?tab=purchased&range=all&per_page=50', null, $tok);
$list = $r['json']['tickets'] ?? [];
check('list: 200 with operator and GLO tickets merged (2 + 6, not the other player\'s)', $r['status'] === 200 && count($list) === 8, 'status '.$r['status'].' count '.count($list));
$ids = array_map(fn ($x) => $x['id'], $list);
$expect = [$op1->ticket_number, $gOpen->ticket_reference, $op2->ticket_number, $gCancel->ticket_reference, $gPend->ticket_reference, $gWin->ticket_reference, $gLose->ticket_reference, $gN3->ticket_reference];
check('list: newest purchase first across both sources', $ids === $expect, json_encode($ids));
$by = array_column($list, null, 'id');
check('GLO rows carry issuer GLO, operator rows do not', ($by[$gOpen->ticket_reference]['issuer'] ?? null) === 'GLO' && ! isset($by[$op1->ticket_number]['issuer']));
check('GLO open draw -> valid', ($by[$gOpen->ticket_reference]['status'] ?? '') === 'valid', (string) ($by[$gOpen->ticket_reference]['status'] ?? ''));
check('GLO cancelled draw -> cancelled', ($by[$gCancel->ticket_reference]['status'] ?? '') === 'cancelled');
check('GLO completed draw with an unverified result -> pending (never "not winning")', ($by[$gPend->ticket_reference]['status'] ?? '') === 'pending' && ($by[$gWin->ticket_reference]['status'] ?? '') === 'pending', ($by[$gPend->ticket_reference]['status'] ?? '').','.($by[$gWin->ticket_reference]['status'] ?? ''));
check('GLO row: price 80.00, prize 0.00, game label, no qr / downloadUrl', ($by[$gOpen->ticket_reference]['price'] ?? '') === '80.00' && ($by[$gOpen->ticket_reference]['prize'] ?? '') === '0.00' && ($by[$gOpen->ticket_reference]['game'] ?? '') === 'GLO L6' && ($by[$gN3->ticket_reference]['game'] ?? '') === 'GLO N3' && ! isset($by[$gOpen->ticket_reference]['qr']) && ! isset($by[$gOpen->ticket_reference]['downloadUrl']));
check('operator rows keep their qr and downloadUrl', isset($by[$op1->ticket_number]['qr']) && isset($by[$op1->ticket_number]['downloadUrl']));
check('page block: total 8, last 1', ($r['json']['page']['total'] ?? 0) === 8 && ($r['json']['page']['last'] ?? 0) === 1, json_encode($r['json']['page'] ?? null));
$p2 = api('GET', '/api/v1/player/tickets?tab=purchased&range=all&per_page=3&page=2', null, $tok);
check('pagination: page 2 of 3 is exactly rows 4-6, total 8, last 3', array_map(fn ($x) => $x['id'], $p2['json']['tickets'] ?? []) === array_slice($expect, 3, 3) && ($p2['json']['page']['total'] ?? 0) === 8 && ($p2['json']['page']['last'] ?? 0) === 3, json_encode($p2['json']['page'] ?? null));
$h = api('GET', '/api/v1/player/tickets?tab=history&range=all&per_page=50', null, $tok);
check('history tab: GLO tickets of completed / cancelled draws only', count(array_filter($h['json']['tickets'] ?? [], fn ($x) => isset($x['issuer']))) === 5 && ! in_array($gOpen->ticket_reference, array_map(fn ($x) => $x['id'], $h['json']['tickets'] ?? []), true), 'rows '.count($h['json']['tickets'] ?? []));
$sv = api('GET', '/api/v1/player/tickets?tab=saved&range=all', null, $tok);
check('saved tab has no GLO tickets', count(array_filter($sv['json']['tickets'] ?? [], fn ($x) => isset($x['issuer']))) === 0);
$sr = api('GET', '/api/v1/player/tickets?tab=purchased&range=all&q=100002', null, $tok);
check('search finds a GLO ticket by number', array_map(fn ($x) => $x['id'], $sr['json']['tickets'] ?? []) === [$gCancel->ticket_reference]);
$st = $r['json']['stats'] ?? [];
check('stats count GLO tickets: total 8', ($st['total'] ?? null) === 8, json_encode($st));
$d1 = api('GET', '/api/v1/player/tickets/'.rawurlencode($gOpen->ticket_reference), null, $tok);
$dt = $d1['json']['ticket'] ?? [];
check('GLO detail by reference: 200, issuer GLO, numbers list', $d1['status'] === 200 && ($dt['issuer'] ?? '') === 'GLO' && ($dt['numbers'][0]['number'] ?? '') === '100001', 'status '.$d1['status'].' '.substr($d1['body'], 0, 140));
check('another player\'s GLO ticket answers 404', api('GET', '/api/v1/player/tickets/'.rawurlencode($gOther->ticket_reference), null, $tok)['status'] === 404);

// ---- stubbed checkers (the matching engines are yours; here only the MAPPING, stats and paid-claim handling are tested) ----
$res = new class extends GloPublicResultService { public function __construct() {} public string $state = 'INTERNAL_RECONCILED'; public function sourceStateFor(?DrawResult $r, ?Draw $d): string { return $this->state; } public function checkSixDigit(string $n, ?string $ref = null): array { return ['won' => $n === '222222', 'total_prize' => '6000000.00', 'matches' => []]; } };
$n3 = new class extends GloN3TicketChecker { public function __construct() {} public function check(int $drawId, string $n): array { return ['won' => $n === '123', 'matches' => [], 'total_prize' => '4000.00']; } };
$svc = new PlayerTicketCenterService(null, null, null, new GloTicketRows($res, $n3));
$range = TicketCenterRange::from('all');
$s = $svc->index($u, 'purchased', $range, 1, 50); $m = array_column($s['tickets'], null, 'id');
check('stub: provable win -> winning with the checker\'s gross prize (claim unpaid)', ($m[$gWin->ticket_reference]['status'] ?? '') === 'winning' && ($m[$gWin->ticket_reference]['prize'] ?? '') === '6000000.00', json_encode($m[$gWin->ticket_reference] ?? null));
check('stub: provable loss -> not_winning', ($m[$gLose->ticket_reference]['status'] ?? '') === 'not_winning');
check('stub: N3 ticket win -> winning 4000.00', ($m[$gN3->ticket_reference]['status'] ?? '') === 'winning' && ($m[$gN3->ticket_reference]['prize'] ?? '') === '4000.00');
check('stub: stats winning = 2 (L6 + N3), and winnings still 0.00 until a claim is paid', ($s['stats']['winning'] ?? null) === 2 && ($s['stats']['winnings'] ?? null) === '0.00', json_encode($s['stats'] ?? null));
$cols = DB::select("SELECT COLUMN_NAME n, COLUMN_TYPE t, IS_NULLABLE nul, COLUMN_DEFAULT d FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'glo_prize_claims' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'");
$ins = ['claim_reference' => 'CLM-'.uniqid(), 'ticket_id' => $gWin->id, 'draw_id' => $gWin->draw_id, 'product' => 'l6', 'prize_category' => 'first', 'ticket_number' => '222222', 'gross_prize' => '6000000.00', 'stamp_duty' => '30000.00', 'net_prize' => '5970000.00', 'claimant_user_id' => $u->id, 'status' => 'paid', 'payment_status' => 'paid', 'claim_channel' => 'bank', 'fingerprint' => hash('sha256', uniqid('', true)), 'hold_status' => 'none', 'submitted_at' => now(), 'paid_at' => now(), 'created_at' => now(), 'updated_at' => now()];
try { DB::table('glo_prize_claims')->insert($ins); } catch (\Throwable $e) { echo 'claim insert failed: '.substr($e->getMessage(), 0, 200)."\nNOT NULL columns without default: ".implode(',', array_map(fn ($c) => $c->n, $cols))."\n"; }
$svc2 = new PlayerTicketCenterService(null, null, null, new GloTicketRows($res, $n3));
$s2 = $svc2->index($u, 'purchased', $range, 1, 50); $m2 = array_column($s2['tickets'], null, 'id');
check('stub: a PAID claim shows the NET prize on the row', ($m2[$gWin->ticket_reference]['prize'] ?? '') === '5970000.00', (string) ($m2[$gWin->ticket_reference]['prize'] ?? 'missing'));
check('stub: winnings total = the paid net only', ($s2['stats']['winnings'] ?? null) === '5970000.00', json_encode($s2['stats'] ?? null));
$res->state = 'FIXTURE_ONLY'; $svc3 = new PlayerTicketCenterService(null, null, null, new GloTicketRows($res, $n3));
$s3 = $svc3->index($u, 'purchased', $range, 1, 50); $m3 = array_column($s3['tickets'], null, 'id');
check('stub: a FIXTURE result never becomes a win or a loss (pending)', ($m3[$gWin->ticket_reference]['status'] ?? '') === 'pending' && ($m3[$gLose->ticket_reference]['status'] ?? '') === 'pending');
$sh = $svc2->show($u, $gWin->ticket_reference, $range);
check('stub: show() by reference returns the winning row with numbers', ($sh['ticket']['status'] ?? '') === 'winning' && isset($sh['ticket']['numbers']));
check('no GLO tickets -> list is the unchanged operator path', (function () use ($svc2) { $x = User::factory()->create(); $t = Ticket::factory()->create(['user_id' => $x->id, 'draw_id' => Draw::factory()->create()->id]); $s = $svc2->index($x, 'purchased', TicketCenterRange::from('all'), 1, 10); return count($s['tickets']) === 1 && ! isset($s['tickets'][0]['issuer']); })());
summary();
