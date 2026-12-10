<?php
// The money journey on a real database: deposit -> bets -> four-eyes result -> publish -> real prize settlement -> My Tickets.
// SIMULATED: only the bank's slip answer (a test provider). Test setup that an operator must do in production: the chart of accounts,
// the draw's number_limits rows, and finance.prize_payout.safety_mode = LIVE BEFORE the first settlement (without it winners are NOT paid).
require __DIR__.'/journey_lib.php';
use App\Models\{Draw, User};
use Illuminate\Support\Facades\{Artisan, DB};

if (DB::table('ledger_accounts')->count() === 0) { Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\LedgerAccountSeeder', '--force' => true]); }

/** One player, one draw: fund 1000.00, bet 20.00 on top 12 (wins) and 30.00 on bottom 34 (loses), publish 654312 / 99, settle in $mode. */
function play(string $mode): array
{
    $p = fundedPlayer('1000.00'); $u = $p['user']; $tok = $p['token']; $w = $p['wallet'];
    $bal = fn () => (string) DB::table('wallets')->where('id', $w->id)->value('balance');
    $ledger = fn () => DB::table('ledger_entries')->where('wallet_id', $w->id)->count();
    $o = ['p' => $p, 'bal' => $bal, 'ledger' => $ledger, 'funded' => $bal(), 'ledger_funded' => $ledger()];
    $draw = Draw::factory()->create(['status' => 'open', 'scheduled_at' => now()->addHours(3), 'betting_close_at' => now()->addHours(2)]);
    $o['draw'] = $draw;
    $o['no_limit'] = api('POST', '/api/v1/bets/purchase', ['draw_id' => $draw->id, 'client_key' => 'journey-bet-key-'.bin2hex(random_bytes(6)), 'items' => [['market' => '2d_top', 'number' => '12', 'stake' => '20.00']]], $tok);
    foreach (['12', '34'] as $n) { DB::table('number_limits')->insert(['draw_id' => $draw->id, 'bet_type' => '2d', 'number' => $n, 'max_amount' => '100000.00', 'maximum_payout_exposure' => '1000000.00', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]); }
    $buy = fn (string $m, string $n, string $s, ?string $k = null) => api('POST', '/api/v1/bets/purchase', ['draw_id' => $draw->id, 'client_key' => $k ?? 'journey-bet-key-'.bin2hex(random_bytes(6)), 'items' => [['market' => $m, 'number' => $n, 'stake' => $s]]], $tok);
    $o['b1'] = $buy('2d_top', '12', '20.00'); $o['b2'] = $buy('2d_bottom', '34', '30.00');
    $o['replay'] = $buy('2d_top', '12', '20.00', $o['b1']['json']['data']['client_key'] ?? 'x');
    $o['after_buy'] = $bal(); $o['ledger_buy'] = $ledger();
    $o['tickets_buy'] = api('GET', '/api/v1/player/tickets?tab=purchased&range=all', null, $tok);
    $maker = User::factory()->create(); $checker = User::factory()->create(); $payload = ['first_prize' => '654312', 'bottom_two' => '99'];
    $lc = app(\App\Services\Draw\DrawLifecycleService::class);
    $lc->close(Draw::find($draw->id)); $lc->markResultPending(Draw::find($draw->id));
    DB::table('draws')->where('id', $draw->id)->update(['scheduled_at' => now()->subMinutes(10), 'betting_close_at' => now()->subHour()]); // the draw time has passed
    app(\App\Services\Draw\DrawResultIngestionService::class)->ingest($draw->id, $payload, 'operator', (int) $maker->id);
    app(\App\Services\Draw\DrawResultConfirmationService::class)->confirm($draw->id, (int) $checker->id, $payload);
    $o['published'] = app(\App\Services\Draw\DrawResultPublicationService::class)->publish($draw->id, [], (int) $checker->id)['draw']->status->value;
    config(['finance.prize_payout.safety_mode' => $mode]);
    app(\App\Services\Draw\RealPrizeSettlementService::class)->settle($draw->id);
    $o['after_settle'] = $bal(); $o['ledger_settle'] = $ledger();
    $o['payouts'] = DB::table('payouts')->where('user_id', $u->id)->get(['status', 'amount', 'wallet_id'])->all();
    $o['bets'] = DB::table('bets')->where('user_id', $u->id)->orderBy('id')->get(['status', 'actual_payout'])->map(fn ($b) => $b->status.':'.$b->actual_payout)->all();
    $o['draw_status'] = Draw::find($draw->id)->status->value;
    $o['history'] = api('GET', '/api/v1/player/tickets?tab=history&range=all', null, $tok);
    $o['u'] = $u; $o['tok'] = $tok;

    return $o;
}

echo "--- run A: prize payouts LIVE ---\n";
$a = play('LIVE');
check('deposit request 201, slip credits it (bank answer simulated), wallet 1000.00, one ledger entry', $a['p']['depositResponse']['status'] === 201 && ($a['p']['slip']->status->value ?? '') === 'credited' && $a['funded'] === '1000.00' && $a['ledger_funded'] === 1, $a['funded']);
check('without number limits the risk engine refuses (fail closed): 422 risk_rejected, wallet untouched', $a['no_limit']['status'] === 422 && ($a['no_limit']['json']['error']['code'] ?? '') === 'risk_rejected');
check('two bets purchased (201, 201); wallet 950.00; 3 ledger entries', $a['b1']['status'] === 201 && $a['b2']['status'] === 201 && $a['after_buy'] === '950.00' && $a['ledger_buy'] === 3, $a['b1']['status'].','.$a['b2']['status'].' '.$a['after_buy']);
check('the same client_key again is a replay (no second purchase)', ($a['replay']['json']['data']['replayed'] ?? null) === true && $a['after_buy'] === '950.00');
$rows = $a['tickets_buy']['json']['tickets'] ?? [];
check('My Tickets lists the 2 bought tickets: valid, with qr and download, total 2', count($rows) === 2 && count(array_filter($rows, fn ($x) => $x['status'] === 'valid' && isset($x['qr']) && isset($x['downloadUrl']))) === 2 && ($a['tickets_buy']['json']['stats']['total'] ?? 0) === 2);
check('result entered by one operator, confirmed by another, published', $a['published'] === 'result_published', $a['published']);
check('LIVE settlement credits the winner: 950.00 + 1800.00 = 2750.00 and a 4th ledger entry', $a['after_settle'] === '2750.00' && $a['ledger_settle'] === 4, $a['after_settle'].' / ledger '.$a['ledger_settle']);
check('one payout row of 1800.00; the 2D top bet won 1800.00, the bottom bet lost; draw completed', count($a['payouts']) === 1 && $a['payouts'][0]->amount === '1800.00' && $a['bets'] === ['won:1800.00', 'lost:0.00'] && $a['draw_status'] === 'completed', json_encode($a['bets']));
$by = array_column($a['history']['json']['tickets'] ?? [], null, 'price'); $stats = $a['history']['json']['stats'] ?? [];
check('My Tickets history agrees with the ledger: winning 1800.00, not_winning; stats winning 1 / winnings 1800.00', ($by['20.00']['status'] ?? '') === 'winning' && ($by['20.00']['prize'] ?? '') === '1800.00' && ($by['30.00']['status'] ?? '') === 'not_winning' && ($stats['winning'] ?? 0) === 1 && ($stats['winnings'] ?? '') === '1800.00', json_encode($stats));
$re = app(\App\Services\Draw\RealPrizeSettlementService::class)->settle($a['draw']->id);
check('settling again changes nothing: alreadySettled, one payout, same balance', ($re->alreadySettled ?? false) === true && ($a['bal'])() === '2750.00' && DB::table('payouts')->where('user_id', $a['u']->id)->count() === 1);

echo "--- run B: prize payouts left at the default DISABLED ---\n";
$b = play('DISABLED');
check('DISABLED: the win is recorded as a PENDING payout (no wallet) and the wallet does NOT move: 950.00', $b['after_settle'] === '950.00' && count($b['payouts']) === 1 && $b['payouts'][0]->status === 'pending' && $b['payouts'][0]->wallet_id === null && $b['ledger_settle'] === 3, $b['after_settle'].' '.json_encode($b['payouts']));
config(['finance.prize_payout.safety_mode' => 'LIVE']);
$re2 = app(\App\Services\Draw\RealPrizeSettlementService::class)->settle($b['draw']->id);
check('switching to LIVE afterwards does NOT pay it: settle() says alreadySettled and the payout stays pending (release it through the payout approval workflow)', ($re2->alreadySettled ?? false) === true && ($b['bal'])() === '950.00' && DB::table('payouts')->where('user_id', $b['u']->id)->value('status') === 'pending', ($b['bal'])());
summary();
