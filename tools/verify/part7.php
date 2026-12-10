<?php
// v3: draw-date search, the CSV export, the VIP tier from real spend, the sidebar promo, and "does every route the header and
// sidebar link to exist". Real kernel, real MySQL, like part1 / part4.
//
// NOT EXECUTED where it was written: that sandbox had no Laravel and no MySQL. It follows part1 / part4 line for line and was
// only linted there (the framework-free classes behind it have their own PHPUnit tests, which did run). Run it against your
// test database:   php tools/verify/part7.php
// A FAIL names exactly what to look at. If a FAIL is the script's own mistake, tell me the line.
require __DIR__.'/lib.php';
use App\Enums\Currency;
use App\Models\{Draw, GloTicket, Ticket, User};
use App\Services\Player\Shell\ShellViewData;
use App\Services\Player\TicketCenter\{PlayerTicketCenterService, TicketCenterRange};
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// api() cannot read a streamed (CSV) body, and the browser asks with Accept any-type + X-Requested-With: same call here, with the stream captured.
function apiStream(string $uri, ?string $token = null): array
{
    global $app, $http;
    $app['auth']->forgetGuards();
    $app['auth']->shouldUse($GLOBALS['__guard']);
    $server = ['HTTP_ACCEPT' => '*/*', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
    if ($token) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
    }
    $req = Request::create($uri, 'GET', [], [], [], $server);
    $res = $http->handle($req);
    ob_start();
    $res->sendContent();
    $body = (string) ob_get_clean();
    $http->terminate($req, $res);

    return ['status' => $res->getStatusCode(), 'body' => $body, 'headers' => $res->headers];
}

$tz = config('app.timezone');
$at = fn (string $ymdHi) => Carbon::createFromFormat('Y-m-d H:i', $ymdHi, $tz);
$site = Currency::site()->value;

$u = User::factory()->create(); $tok = $u->createToken('t')->plainTextToken;
$o = User::factory()->create(); $otok = $o->createToken('t')->plainTextToken;
$dA1 = Draw::factory()->create(['status' => 'open', 'scheduled_at' => $at('2031-11-16 22:00')]);
$dA2 = Draw::factory()->create(['status' => 'open', 'scheduled_at' => $at('2031-11-16 21:30')]);
$dB = Draw::factory()->create(['status' => 'open', 'scheduled_at' => $at('2031-11-17 10:00')]);
$dOld = Draw::factory()->create(['status' => 'open', 'scheduled_at' => $at('2031-11-20 10:00')]);
$mk = fn (User $who, Draw $d, string $amount, $issued, array $extra = []) => Ticket::factory()->create(array_merge(
    ['user_id' => $who->id, 'draw_id' => $d->id, 'total_amount' => $amount, 'currency' => $site, 'issued_at' => $issued], $extra));
$tA1 = $mk($u, $dA1, '80.00', now()->subDays(1)->subHours(1));
$tA2 = $mk($u, $dA2, '40.00', now()->subDays(2)->subHours(1));
$tB = $mk($u, $dB, '30.00', now()->subDays(3)->subHours(1));
$tOld = $mk($u, $dOld, '10.00', now()->subDays(40));
$tCancelled = $mk($u, $dOld, '1000.00', now()->subDays(4), ['status' => 'cancelled', 'cancelled_at' => now()]);
$tO = $mk($o, $dA1, '80.00', now()->subDays(1)->subHours(2)); // another player, same draw as $tA1
$g = new GloTicket(['draw_id' => $dA1->id, 'product' => 'l6', 'ticket_number' => '100001', 'set_series' => '7', 'owner_user_id' => $u->id, 'price' => '80.00', 'currency' => 'THB', 'status' => 'purchased']);
$g->created_at = now()->subDays(5); $g->updated_at = now()->subDays(5); $g->save(); $g = $g->fresh();

$list = fn (string $q = '', string $tab = 'purchased', ?string $token = null) => api('GET', '/api/v1/player/tickets?tab='.$tab.'&range=all&per_page=50'.($q !== '' ? '&q='.rawurlencode($q) : ''), null, $token ?? $tok);
$ids = fn (array $r) => array_map(fn ($x) => $x['id'], $r['json']['tickets'] ?? []);
$csv = function (string $body): array {
    $b = preg_replace('/^\xEF\xBB\xBF/', '', $body);

    return array_map('str_getcsv', preg_split('/\r\n/', rtrim((string) $b, "\r\n")));
};
$csvIds = fn (array $rows) => array_column(array_slice($rows, 1), 0);

// ---- 1. search by DRAW DATE (the placeholder promises it) ----
$expectA = [$tA1->ticket_number, $tA2->ticket_number, $g->ticket_reference]; // newest purchase first: the two operator tickets, then the GLO ticket
foreach (['16 Nov 2031', '16 November 2031', 'Nov 16, 2031', '2031-11-16', '16/11/2031', '16.11.2031', '16-11-2031'] as $term) {
    $r = $list($term);
    check("date search \"$term\": the draws of that day only (2 operator tickets + 1 GLO ticket)", $r['status'] === 200 && $ids($r) === $expectA, 'status '.$r['status'].' '.json_encode($ids($r)));
}
check('date search "17 Nov 2031": only the ticket of that draw', $ids($list('17 Nov 2031')) === [$tB->ticket_number], json_encode($ids($list('17 Nov 2031'))));
$none = $list('19 Nov 2031');
check('a day without draws: an empty list, not an error', $none['status'] === 200 && $ids($none) === [], 'status '.$none['status']);
$feb = $list('31 Feb 2031');
check('"31 Feb 2031" is not a date: an empty list, not an error', $feb['status'] === 200 && $ids($feb) === [], 'status '.$feb['status']);
check('another player\'s ticket on the same draw never appears', ! in_array($tO->ticket_number, $ids($list('16 Nov 2031'))));
check('the ticket-number search still works', $ids($list($tA1->ticket_number)) === [$tA1->ticket_number], json_encode($ids($list($tA1->ticket_number))));
check('a stray character in the search box is cleaned, not a 422', $list('16 Nov 2031 <script>')['status'] === 200);

// ---- 2. CSV export ----
$full = apiStream('/api/v1/player/tickets/export?tab=purchased&range=all', $tok);
$h = $full['headers'];
$rows = $csv($full['body']);
check('export: 200 text/csv', $full['status'] === 200 && str_contains((string) $h->get('Content-Type'), 'text/csv'), 'status '.$full['status'].' '.$h->get('Content-Type'));
check('export: Content-Disposition names the file my-tickets-purchased-all-YYYYMMDD.csv', preg_match('/attachment; filename="?my-tickets-purchased-all-\d{8}\.csv"?/', (string) $h->get('Content-Disposition')) === 1, (string) $h->get('Content-Disposition'));
check('export: not cacheable and nosniff', str_contains((string) $h->get('Cache-Control'), 'no-store') && $h->get('X-Content-Type-Options') === 'nosniff');
check('export: starts with the UTF-8 BOM', substr($full['body'], 0, 3) === "\xEF\xBB\xBF");
check('export: header row', ($rows[0] ?? []) === ['Ticket ID', 'Number', 'Game', 'Issuer', 'Draw', 'Purchased', 'Price', 'Prize', 'Currency', 'Status'], json_encode($rows[0] ?? null));
check('export: exactly the tickets the list shows, in the same order (the file never disagrees with the screen)', $csvIds($rows) === $ids($list()), json_encode($csvIds($rows)).' vs '.json_encode($ids($list())));
check('export: another player\'s ticket is not in it', ! in_array($tO->ticket_number, $csvIds($rows)));
$glo = array_values(array_filter(array_slice($rows, 1), fn ($r) => $r[0] === $g->ticket_reference))[0] ?? [];
check('export: the GLO ticket is in it with Issuer GLO', ($glo[3] ?? '') === 'GLO', json_encode($glo));
check('export: not truncated', $h->get('X-Export-Truncated') === '0');
$d = apiStream('/api/v1/player/tickets/export?tab=purchased&range=all&q='.rawurlencode('16 Nov 2031'), $tok);
check('export honours the search: the same 3 tickets as the date search', $csvIds($csv($d['body'])) === $expectA, json_encode($csvIds($csv($d['body']))));
$r30 = apiStream('/api/v1/player/tickets/export?tab=purchased&range=30d', $tok);
check('export honours the date range: the 40-day-old ticket is in "all" only', in_array($tOld->ticket_number, $csvIds($rows)) && ! in_array($tOld->ticket_number, $csvIds($csv($r30['body']))));
$v = apiStream('/api/v1/player/tickets/export?tab=verification&range=all', $tok);
check('export from the verification page is the purchased list', $csvIds($csv($v['body'])) === $csvIds($rows) && str_contains((string) $v['headers']->get('Content-Disposition'), 'my-tickets-purchased-'));
$mine = apiStream('/api/v1/player/tickets/export?range=all', $otok);
check('export of another player: only that player\'s ticket', $csvIds($csv($mine['body'])) === [$tO->ticket_number], json_encode($csvIds($csv($mine['body']))));
$anon = apiStream('/api/v1/player/tickets/export?range=all', null);
check('export without a login: 401 (JSON), not a redirect to the login page', $anon['status'] === 401, 'status '.$anon['status']);
$bad = apiStream('/api/v1/player/tickets/export?tab=nope', $tok);
check('export with an unknown tab: 422, not a file', $bad['status'] === 422, 'status '.$bad['status']);
try {
    $m = $app['router']->getRoutes()->match(Request::create('/api/v1/player/tickets/export', 'GET'));
    check('routing: /tickets/export reaches the export route, not the {ticket} route', $m->getName() === 'api.v1.player.tickets.export', (string) $m->getName());
} catch (\Throwable $e) {
    check('routing: /tickets/export reaches the export route (run php tools/apply-v3.php first)', false, substr($e->getMessage(), 0, 120));
}
$cap = PlayerTicketCenterService::EXPORT_MAX;
$big = User::factory()->create(); $btok = $big->createToken('t')->plainTextToken;
Ticket::factory()->count($cap + 1)->create(['user_id' => $big->id, 'draw_id' => $dA1->id, 'total_amount' => '1.00', 'currency' => $site, 'issued_at' => now()->subHours(2)]);
$bx = apiStream('/api/v1/player/tickets/export?tab=purchased&range=all', $btok);
$bRows = $csv($bx['body']);
check("export cap: exactly $cap rows + the header, X-Export-Truncated 1", count($bRows) === $cap + 1 && $bx['headers']->get('X-Export-Truncated') === '1' && $bx['headers']->get('X-Export-Limit') === (string) $cap, count($bRows).' lines, truncated='.$bx['headers']->get('X-Export-Truncated'));

// ---- 3. VIP tier: the operator's levels + the player's REAL spend (confirmed tickets in the site currency) ----
$all = TicketCenterRange::from('all');
$tier = fn (User $who) => PlayerTicketCenterService::wired()->index($who, 'purchased', $all, 1, 1)['user']['tier'] ?? 'MISSING';
$levels = fn (string $gold) => [['name' => 'VIP Bronze', 'min_spend' => '0'], ['name' => 'VIP Silver', 'min_spend' => '100'], ['name' => 'VIP Gold', 'min_spend' => $gold]];
config(['vip.levels' => []]);
check('VIP: no levels configured -> tier null (nothing invented)', $tier($u) === null, var_export($tier($u), true));
config(['vip.levels' => $levels('500')]);
check("VIP: 160.00 spent ($site, confirmed tickets only; the 1000.00 cancelled ticket and the GLO ticket do not count) -> VIP Silver", $tier($u) === 'VIP Silver', var_export($tier($u), true));
config(['vip.levels' => $levels('160.00')]);
check('VIP: reaching a threshold exactly counts -> VIP Gold', $tier($u) === 'VIP Gold', var_export($tier($u), true));
config(['vip.levels' => $levels('500')]);
check('VIP: another player has their own spend (80.00 -> VIP Bronze)', $tier($o) === 'VIP Bronze', var_export($tier($o), true));
check('VIP: the same tier reaches the browser over HTTP', (api('GET', '/api/v1/player/tickets?tab=verification', null, $tok)['json']['user']['tier'] ?? null) === 'VIP Silver');
config(['vip.levels' => [['name' => '', 'min_spend' => 'x'], 'junk']]);
check('VIP: a malformed level is ignored, the page still answers, no tier', $tier($u) === null, var_export($tier($u), true));
config(['vip.levels' => []]);

// ---- 4. sidebar promo: operator campaigns only ----
config(['promotions.sidebar' => []]);
check('promo: nothing configured -> null (the VIP Club card shows)', ShellViewData::promo() === null);
config(['promotions.sidebar' => [['title' => 'Test offer', 'cta' => 'Open', 'route' => 'player.tickets.index']]]);
$p = ShellViewData::promo();
check('promo: a campaign with an existing route -> a card with the real URL', ($p['title'] ?? '') === 'Test offer' && ($p['url'] ?? '') === route('player.tickets.index'), json_encode($p));
config(['promotions.sidebar' => [['title' => 'x', 'cta' => 'y', 'route' => 'no.such.route']]]);
check('promo: an unknown route -> null (no dead button)', ShellViewData::promo() === null);
config(['promotions.sidebar' => [['title' => 'x', 'cta' => 'y', 'route' => 'player.tickets.index', 'ends_at' => now()->subMinute()->toIso8601String()]]]);
check('promo: an expired campaign -> null', ShellViewData::promo() === null);
config(['promotions.sidebar' => []]);

// ---- 5. every route the header, the sidebar and the page link to must exist (a missing one is a dead "#" link) ----
foreach (['home', 'logout', 'player.dashboard', 'player.bet', 'player.draws', 'player.bets', 'player.wallet', 'player.deposit', 'player.wallet.conversion',
    'notifications.index', 'account.verification', 'player.settings.portal', 'player.tickets.index', 'player.tickets.saved', 'player.tickets.shared',
    'player.tickets.history', 'player.tickets.verification', 'account.grade', 'member.rewards', 'player.referral', 'support.index',
    'api.v1.player.tickets', 'api.v1.player.tickets.show', 'api.v1.player.tickets.export', 'api.v1.glo.prize-check'] as $name) {
    check("route exists: $name", Route::has($name));
}
check('route exists: settings.index or player.security (the Settings links)', Route::has('settings.index') || Route::has('player.security'));

summary();
