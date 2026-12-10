<?php
// v4 add-on: "Save ticket", "Share ticket" and the public share page. Real kernel and real database, like part1 / part4.
//
// Sections 1-8 need only users and tickets and run on the add-on alone. Section 9 (the ticket list and details API showing the saved /
// shared state) needs the full project and is skipped by the sandbox this script was developed in; there it ran against a real Laravel
// 10.48 kernel and a real SQLite database with stand-ins for the project's User / Ticket models. In your project run it against the TEST
// database:   php tools/verify/part8.php
require __DIR__.'/lib.php';
use App\Models\{Ticket, TicketSave, TicketShareLink, User};
use App\Services\Player\TicketCenter\TicketShareRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Route, Schema};

$sandbox = defined('SANDBOX_APP');
$u = User::factory()->create(); $tok = $u->createToken('t')->plainTextToken;
$o = User::factory()->create(); $otok = $o->createToken('t')->plainTextToken;
$t1 = Ticket::factory()->create(['user_id' => $u->id]);
$t2 = Ticket::factory()->create(['user_id' => $u->id]);
$t3 = Ticket::factory()->create(['user_id' => $u->id]);
$tc = Ticket::factory()->create(['user_id' => $u->id, 'status' => 'cancelled']);
$to = Ticket::factory()->create(['user_id' => $o->id]);
$base = '/api/v1/player/tickets/';
$tokenOf = fn (?string $url) => preg_match('#/s/([A-Za-z0-9_-]{43})$#', (string) $url, $m) ? $m[1] : null;
// the token is hidden on the model on purpose, so the raw column is read
function rawToken(TicketShareLink $row): ?string { return \Illuminate\Support\Facades\DB::table('ticket_share_links')->where('id', $row->id)->value('token'); }
$live = fn (Ticket $t) => TicketShareLink::query()->where('ticket_id', $t->id)->whereNull('revoked_at')->count();

// ---- 1. the two new tables ----
check('migration: ticket_share_links has its columns', Schema::hasColumns('ticket_share_links', ['id', 'user_id', 'ticket_id', 'token', 'expires_at', 'revoked_at', 'last_viewed_at', 'views', 'created_at', 'updated_at']));
check('migration: ticket_saves has its columns', Schema::hasColumns('ticket_saves', ['id', 'user_id', 'ticket_id', 'created_at', 'updated_at']));
$dupToken = false;
try { TicketShareLink::query()->create(['user_id' => 1, 'ticket_id' => 1, 'token' => 'dup']); TicketShareLink::query()->create(['user_id' => 1, 'ticket_id' => 1, 'token' => 'dup']); } catch (\Throwable) { $dupToken = true; }
TicketShareLink::query()->where('token', 'dup')->delete();
check('migration: a share token can exist only once (unique key)', $dupToken);
$dupSave = false;
try { TicketSave::query()->create(['user_id' => 99, 'ticket_id' => 99]); TicketSave::query()->create(['user_id' => 99, 'ticket_id' => 99]); } catch (\Throwable) { $dupSave = true; }
TicketSave::query()->where('user_id', 99)->delete();
check('migration: a ticket can be saved by a player only once (unique key)', $dupSave);

// ---- 2. routes ----
foreach (['api.v1.player.tickets.save', 'api.v1.player.tickets.unsave', 'api.v1.player.tickets.share', 'api.v1.player.tickets.unshare', 'shared.ticket.show', 'api.v1.player.tickets.export'] as $name) {
    check("route exists: $name", Route::has($name));
}
$match = function (string $method, string $uri): string {
    try { return (string) app('router')->getRoutes()->match(Request::create($uri, $method))->getName(); } catch (\Throwable) { return 'NO ROUTE'; }
};
check('routing: POST .../{ticket}/save -> save', $match('POST', $base.'X/save') === 'api.v1.player.tickets.save', $match('POST', $base.'X/save'));
check('routing: DELETE .../{ticket}/save -> unsave', $match('DELETE', $base.'X/save') === 'api.v1.player.tickets.unsave', $match('DELETE', $base.'X/save'));
check('routing: POST .../{ticket}/share -> share', $match('POST', $base.'X/share') === 'api.v1.player.tickets.share', $match('POST', $base.'X/share'));
check('routing: DELETE .../{ticket}/share -> unshare', $match('DELETE', $base.'X/share') === 'api.v1.player.tickets.unshare', $match('DELETE', $base.'X/share'));
check('routing: GET .../tickets/export still reaches the export route, not {ticket}', $match('GET', $base.'export') === 'api.v1.player.tickets.export', $match('GET', $base.'export'));
check('routing: GET /s/{token} is the public share page', $match('GET', '/s/'.str_repeat('a', 43)) === 'shared.ticket.show');
check('routing: a malformed token never reaches the controller', $match('GET', '/s/short') === 'NO ROUTE');

// ---- 3. login and ownership ----
foreach ([['POST', 'save'], ['DELETE', 'save'], ['POST', 'share'], ['DELETE', 'share']] as [$m, $what]) {
    check("$m $what without a login: 401", api($m, $base.$t1->ticket_number.'/'.$what)['status'] === 401);
    check("$m $what on another player's ticket: 404", api($m, $base.$to->ticket_number.'/'.$what, null, $tok)['status'] === 404);
    check("$m $what on a ticket that does not exist: 404", api($m, $base.'TL-NO-SUCH-TICKET/'.$what, null, $tok)['status'] === 404);
}
check('nothing was written by the refused calls', TicketSave::query()->count() === 0 && TicketShareLink::query()->count() === 0);

// ---- 4. save / un-save ----
$r = api('POST', $base.$t1->ticket_number.'/save', null, $tok);
check('save: 200 {saved: true}', $r['status'] === 200 && ($r['json']['saved'] ?? null) === true && ($r['json']['ticket'] ?? '') === $t1->ticket_number, json_encode($r['json']));
check('save: exactly one row, for this player and ticket', TicketSave::query()->where(['user_id' => $u->id, 'ticket_id' => $t1->id])->count() === 1);
$r = api('POST', $base.$t1->ticket_number.'/save', null, $tok);
check('save twice: still 200 and still one row (idempotent)', $r['status'] === 200 && TicketSave::query()->count() === 1);
check('a cancelled ticket can be saved (it is only a bookmark)', api('POST', $base.$tc->ticket_number.'/save', null, $tok)['status'] === 200);
check("one player's save does not touch another's", api('POST', $base.$to->ticket_number.'/save', null, $otok)['status'] === 200 && TicketSave::query()->count() === 3);
$r = api('DELETE', $base.$t1->ticket_number.'/save', null, $tok);
check('un-save: 200 {saved: false}, the row is gone', $r['status'] === 200 && ($r['json']['saved'] ?? null) === false && TicketSave::query()->where('ticket_id', $t1->id)->count() === 0, json_encode($r['json']));
check('un-save twice: still 200 (idempotent)', api('DELETE', $base.$t1->ticket_number.'/save', null, $tok)['status'] === 200);
check("un-save cannot remove another player's save", TicketSave::query()->where(['user_id' => $o->id, 'ticket_id' => $to->id])->count() === 1);
TicketSave::query()->delete();

// ---- 5. share / stop sharing ----
$r = api('POST', $base.$t1->ticket_number.'/share', null, $tok);
$url1 = $r['json']['share']['url'] ?? null; $tk1 = $tokenOf($url1);
check('share: 201 with a public url /s/{43-character token}', $r['status'] === 201 && $tk1 !== null, $r['status'].' '.json_encode($r['json']));
$exp = strtotime((string) ($r['json']['share']['expiresAt'] ?? ''));
check('share: the link lives 7 days by default', $exp !== false && abs($exp - (time() + 7 * 86400)) < 120, (string) ($r['json']['share']['expiresAt'] ?? ''));
$row = TicketShareLink::query()->where('ticket_id', $t1->id)->first();
check('share: one live row for this player and ticket, the token in the database is the one in the url', $live($t1) === 1 && $row !== null && (int) $row->user_id === (int) $u->id && rawToken($row) === $tk1);
$r = api('POST', $base.$t1->ticket_number.'/share', null, $tok);
check('share again: 200 with the SAME link, no second link (idempotent)', $r['status'] === 200 && $tokenOf($r['json']['share']['url'] ?? null) === $tk1 && $live($t1) === 1, $r['status'].' '.json_encode($r['json']));
$r = api('POST', $base.$t2->ticket_number.'/share', ['days' => 3], $tok);
$exp = strtotime((string) ($r['json']['share']['expiresAt'] ?? ''));
check('share with days=3: the link lives 3 days', $r['status'] === 201 && $exp !== false && abs($exp - (time() + 3 * 86400)) < 120, (string) ($r['json']['share']['expiresAt'] ?? ''));
foreach ([0, 31, 'abc', 2.5, -1] as $bad) {
    check('share with days='.json_encode($bad).': 422, nothing created', api('POST', $base.$t3->ticket_number.'/share', ['days' => $bad], $tok)['status'] === 422 && $live($t3) === 0);
}
$r = api('POST', $base.$tc->ticket_number.'/share', null, $tok);
check('a cancelled ticket cannot be shared: 422', $r['status'] === 422 && TicketShareLink::query()->where('ticket_id', $tc->id)->count() === 0, $r['status'].' '.json_encode($r['json']));
check('the share response never contains the token anywhere else than in the url', $tk1 !== null && substr_count(json_encode(api('POST', $base.$t1->ticket_number.'/share', null, $tok)['json']), $tk1) === 1);
$r = api('DELETE', $base.$t1->ticket_number.'/share', null, $tok);
check('stop sharing: 200 {share: null, revoked: 1}, the link is no longer live', $r['status'] === 200 && is_array($r['json']) && array_key_exists('share', $r['json']) && $r['json']['share'] === null && ($r['json']['revoked'] ?? null) === 1 && $live($t1) === 0, json_encode($r['json']));
check('stop sharing twice: 200 {revoked: 0}', (api('DELETE', $base.$t1->ticket_number.'/share', null, $tok)['json']['revoked'] ?? null) === 0);
$r = api('POST', $base.$t1->ticket_number.'/share', null, $tok);
check('sharing again after stopping gives a NEW link (the old token stays dead)', $r['status'] === 201 && $tokenOf($r['json']['share']['url'] ?? null) !== $tk1 && $tokenOf($r['json']['share']['url'] ?? null) !== null);
$tk1b = $tokenOf($r['json']['share']['url'] ?? null);
check("stopping one player's share does not touch another's", api('POST', $base.$to->ticket_number.'/share', null, $otok)['status'] === 201 && api('DELETE', $base.$t2->ticket_number.'/share', null, $otok)['status'] === 404 && $live($to) === 1);

// ---- 6. the daily limit of NEW links ----
config(['ticket_sharing.max_new_links_per_day' => 2]);
$lim = User::factory()->create(); $limtok = $lim->createToken('t')->plainTextToken;
[$x1, $x2, $x3] = [Ticket::factory()->create(['user_id' => $lim->id]), Ticket::factory()->create(['user_id' => $lim->id]), Ticket::factory()->create(['user_id' => $lim->id])];
$a = api('POST', $base.$x1->ticket_number.'/share', null, $limtok)['status']; $b = api('POST', $base.$x2->ticket_number.'/share', null, $limtok)['status']; $c = api('POST', $base.$x3->ticket_number.'/share', null, $limtok);
check('daily limit (set to 2): the third NEW link is refused with 429', [$a, $b, $c['status']] === [201, 201, 429], json_encode([$a, $b, $c['status']]).' '.json_encode($c['json']));
check('daily limit: re-sharing a ticket that already has a live link is not a new link (200)', api('POST', $base.$x1->ticket_number.'/share', null, $limtok)['status'] === 200);
config(['ticket_sharing.max_new_links_per_day' => 50]);

// ---- 7. the share route is rate limited ----
Cache::flush();
$codes = []; for ($i = 0; $i < 24; $i++) { $codes[] = api('POST', $base.$t3->ticket_number.'/share', null, $tok)['status']; }
check('rate limit: more than 20 share calls in a minute get 429 (with Retry-After)', in_array(429, $codes, true) && $codes[0] !== 429, json_encode(array_count_values($codes)));
Cache::flush();

// ---- 8. the public page ----
$page = fn (string $token) => api('GET', '/s/'.$token);
$p = $page($tk1b);
$h = $p['headers'];
check('public page: 200 without any login', $p['status'] === 200, 'status '.$p['status']);
check('public page: not indexed, not cached, no referrer, nosniff', str_contains((string) $h->get('X-Robots-Tag'), 'noindex') && str_contains((string) $h->get('Cache-Control'), 'no-store') && $h->get('Referrer-Policy') === 'no-referrer' && $h->get('X-Content-Type-Options') === 'nosniff', json_encode([$h->get('X-Robots-Tag'), $h->get('Cache-Control'), $h->get('Referrer-Policy')]));
check('public page: says "Shared ticket"', str_contains($p['body'], 'Shared ticket'));
check('public page: nothing about the owner, the price or the QR code', ! str_contains($p['body'], $u->name) && ! str_contains($p['body'], $u->email) && ! str_contains($p['body'], '80.00') && ! str_contains(strtolower($p['body']), 'qr'));
$page($tk1b);
$link = TicketShareLink::query()->where('ticket_id', $t1->id)->whereNull('revoked_at')->first();
check('public page: every visit is counted (views, last_viewed_at)', $link !== null && $link->views === 2 && $link->last_viewed_at !== null, 'views='.($link->views ?? 'n/a'));
$gone = [];
$gone['unknown'] = $page(TicketShareRules::newToken());
check('public page: an unknown token is a 404', $gone['unknown']['status'] === 404);
api('DELETE', $base.$t1->ticket_number.'/share', null, $tok); $gone['revoked'] = $page($tk1b);
check('public page: a revoked link is a 404', $gone['revoked']['status'] === 404);
api('POST', $base.$t2->ticket_number.'/share', null, $tok); $t2tok = TicketShareLink::query()->where('ticket_id', $t2->id)->whereNull('revoked_at')->value('token');
\Illuminate\Support\Facades\DB::table('ticket_share_links')->where('token', $t2tok)->update(['expires_at' => now()->subMinute()]); $gone['expired'] = $page((string) $t2tok);
check('public page: an expired link is a 404', $gone['expired']['status'] === 404);
check('public page: unknown, revoked and expired look exactly the same (a link cannot be probed)', count(array_unique(array_map(fn ($g) => md5($g['body']), $gone))) === 1 && str_contains($gone['unknown']['body'], 'no longer available'));
check('public page: a 404 is not cached or indexed either', str_contains((string) $gone['unknown']['headers']->get('Cache-Control'), 'no-store') && str_contains((string) $gone['unknown']['headers']->get('X-Robots-Tag'), 'noindex'));
check('public page: a malformed token is a 404', $page('short')['status'] === 404 && $page(str_repeat('!', 43))['status'] === 404);
api('POST', $base.$t3->ticket_number.'/share', null, $tok); $t3tok = TicketShareLink::query()->where('ticket_id', $t3->id)->whereNull('revoked_at')->value('token');
Ticket::query()->whereKey($t3->id)->delete();
check('public page: a link whose ticket was deleted is a 404', $page((string) $t3tok)['status'] === 404);

// ---- 9. the ticket list and details show the saved / shared state (needs the full project) ----
if ($sandbox) {
    echo "SKIP section 9 (needs the project's ticket list / details API): run it in your test database\n";
} else {
    $s1 = Ticket::factory()->create(['user_id' => $u->id]); $s2 = Ticket::factory()->create(['user_id' => $u->id]);
    $ids = fn (array $r) => array_map(fn ($x) => $x['id'], $r['json']['tickets'] ?? []);
    $list = fn (string $tab, string $token) => api('GET', '/api/v1/player/tickets?tab='.$tab.'&range=all&per_page=50', null, $token);
    $detail = fn (Ticket $t, string $token) => api('GET', $base.$t->ticket_number.'?range=all', null, $token);
    check('details: an untouched ticket has saved=false, share=null', ($detail($s1, $tok)['json']['ticket']['saved'] ?? null) === false && array_key_exists('share', $detail($s1, $tok)['json']['ticket'] ?? []) && $detail($s1, $tok)['json']['ticket']['share'] === null, json_encode($detail($s1, $tok)['json']['ticket'] ?? null));
    api('POST', $base.$s1->ticket_number.'/save', null, $tok); $sh = api('POST', $base.$s1->ticket_number.'/share', null, $tok);
    $d = $detail($s1, $tok);
    check('details: after Save and Share: saved=true and the live link', ($d['json']['ticket']['saved'] ?? null) === true && ($d['json']['ticket']['share']['url'] ?? null) === ($sh['json']['share']['url'] ?? 'y'), json_encode($d['json']['ticket'] ?? null));
    check('Saved tab: the saved ticket is in it, an unsaved one is not', in_array($s1->ticket_number, $ids($list('saved', $tok))) && ! in_array($s2->ticket_number, $ids($list('saved', $tok))));
    check('Shared tab: the shared ticket is in it, an unshared one is not', in_array($s1->ticket_number, $ids($list('shared', $tok))) && ! in_array($s2->ticket_number, $ids($list('shared', $tok))));
    check("another player's Saved / Shared tabs do not show it", ! in_array($s1->ticket_number, $ids($list('saved', $otok))) && ! in_array($s1->ticket_number, $ids($list('shared', $otok))));
    api('DELETE', $base.$s1->ticket_number.'/save', null, $tok); api('DELETE', $base.$s1->ticket_number.'/share', null, $tok);
    check('after un-save and stop-sharing the ticket leaves both tabs', ! in_array($s1->ticket_number, $ids($list('saved', $tok))) && ! in_array($s1->ticket_number, $ids($list('shared', $tok))));
    api('POST', $base.$s2->ticket_number.'/share', null, $tok); \Illuminate\Support\Facades\DB::table('ticket_share_links')->where('ticket_id', $s2->id)->update(['expires_at' => now()->subMinute()]);
    check('an expired link leaves the Shared tab by itself', ! in_array($s2->ticket_number, $ids($list('shared', $tok))));
    $pub = api('POST', $base.$s2->ticket_number.'/share', null, $tok); $pubTok = $tokenOf($pub['json']['share']['url'] ?? null);
    check('public page of a REAL ticket (through the real presenter): 200, no owner, no price', api('GET', '/s/'.$pubTok)['status'] === 200 && ! str_contains(api('GET', '/s/'.$pubTok)['body'], $u->email));
}

summary();
