<?php
// Money OUT on a real database: bank account -> staff verification -> withdrawal request (funds reserved) -> staff approval -> completion.
// SIMULATED / not exercised: the bank transfer itself (staff record the bank reference; nothing contacts a bank) and the deposit's slip answer (test double).
require __DIR__.'/journey_lib.php';
use App\Models\{MemberBankAccount, User, Withdrawal};
use Illuminate\Support\Facades\{Artisan, DB};

if (DB::table('ledger_accounts')->count() === 0) { Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\LedgerAccountSeeder', '--force' => true]); }
$p = fundedPlayer('3000.00'); $u = $p['user']; $tok = $p['token']; $w = $p['wallet'];
$bal = fn () => (string) DB::table('wallets')->where('id', $w->id)->value('balance');
$wallet = fn () => api('GET', '/api/v1/wallet', null, $tok)['json']['data']['wallet'] ?? [];
$ledger = fn () => DB::table('ledger_entries')->where('wallet_id', $w->id)->count();
check('funded: wallet 3000.00', $bal() === '3000.00', $bal());
$ba = api('POST', '/api/v1/me/bank-accounts', ['bank_code' => 'SCB', 'account_name' => 'Somchai Test', 'account_number' => '123-4-'.random_int(10000, 99999).'-'.random_int(0, 9), 'is_default' => true], $tok);
$acct = $ba['json']['data']['bank_account'] ?? [];
check('bank account registered: 201, pending_verification, number masked', $ba['status'] === 201 && ($acct['status'] ?? '') === 'pending_verification' && str_starts_with((string) ($acct['masked_number'] ?? ''), "\u{2022}"), json_encode($acct));
$key = fn () => 'journey-wd-'.bin2hex(random_bytes(8));
$ask = fn (string $amount, ?string $k = null) => \Illuminate\Support\Facades\Cache::flush() || true ? api('POST', '/api/v1/withdrawals', ['amount' => $amount, 'method' => 'bank_transfer', 'currency' => 'THB', 'member_bank_account_id' => $acct['id'], 'idempotency_key' => $k ?? $key()], $tok) : null; // the withdrawal throttle lives in the cache; it is cleared per request here only so one script can make several requests
$r = $ask('1000.00'); check('an unverified bank account is refused (422 withdrawal_refused)', $r['status'] === 422 && ($r['json']['error']['code'] ?? '') === 'withdrawal_refused', $r['status'].' '.($r['json']['error']['message'] ?? ''));
app(\App\Services\Account\MemberBankAccountService::class)->verify(MemberBankAccount::findOrFail($acct['id']), User::factory()->create(), 'journey: statement checked');
$r = $ask('300.00'); check('below the minimum (1000.00) is refused', $r['status'] === 422 && str_contains((string) ($r['json']['error']['message'] ?? ''), 'permitted range'), $r['status'].' '.($r['json']['error']['message'] ?? ''));
$k1 = $key(); $r = $ask('1000.00', $k1); $wd = $r['json']['data']['withdrawal'] ?? [];
check('withdrawal of 1000.00 requested: 201, pending', $r['status'] === 201 && ($wd['status'] ?? '') === 'pending' && ($wd['net_amount'] ?? '') === '1000.00', $r['status'].' '.json_encode($wd));
$ws = $wallet(); check('funds are reserved, not yet debited: balance 3000.00, reserved 1000.00, available 2000.00', ($ws['balance'] ?? '') === '3000.00' && ($ws['reserved_balance'] ?? '') === '1000.00' && ($ws['available_balance'] ?? '') === '2000.00', json_encode(array_intersect_key($ws, array_flip(['balance', 'reserved_balance', 'available_balance']))));
$r2 = $ask('1000.00', $k1);
check('the same idempotency_key again is a replay: one withdrawal row, reserved still 1000.00', Withdrawal::query()->where('user_id', $u->id)->count() === 1 && ($wallet()['reserved_balance'] ?? '') === '1000.00', (string) $r2['status']);
$r3 = $ask('2500.00'); check('a second request larger than the available 2000.00 is refused', $r3['status'] >= 400 && Withdrawal::query()->where('user_id', $u->id)->count() === 1, $r3['status'].' '.($r3['json']['error']['message'] ?? ''));
$row = Withdrawal::query()->where('user_id', $u->id)->latest('id')->first(); $staff = User::factory()->create();
$ap = app(\App\Services\Finance\WithdrawalApprovalService::class)->approve($row->fresh(), (int) $staff->id, 'journey approval');
check('staff (a different person) approves; amount reserved 1000.00', ($ap['reserved'] ?? '') === '1000.00', json_encode($ap['reserved'] ?? null));
check('marked processing', app(\App\Services\Finance\WithdrawalApprovalService::class)->markProcessing($row->fresh())->status->value === 'processing');
$l0 = $ledger();
$done = app(\App\Services\Finance\WithdrawalCompletionService::class)->complete($row->fresh(), null, ['provider_reference' => 'MANUAL-BANK-REF-'.strtoupper(bin2hex(random_bytes(3)))]);
check('completion debits the wallet once: balance 2000.00, one more ledger entry, withdrawal completed with the bank reference', ($done['debited'] ?? false) === true && $bal() === '2000.00' && $ledger() === $l0 + 1 && Withdrawal::find($row->id)->status->value === 'completed' && str_starts_with((string) Withdrawal::find($row->id)->provider_reference, 'MANUAL-BANK-REF-'), $bal().' ledger '.$l0.'->'.$ledger());
$ws = $wallet(); check('nothing is reserved any more and the available balance equals the balance', ($ws['reserved_balance'] ?? '') === '0.00' && ($ws['available_balance'] ?? '') === '2000.00', json_encode(array_intersect_key($ws, array_flip(['balance', 'reserved_balance', 'available_balance']))));
$again = app(\App\Services\Finance\WithdrawalCompletionService::class)->complete(Withdrawal::find($row->id), null, ['provider_reference' => Withdrawal::find($row->id)->provider_reference]);
check('completing again is a replay: no second debit', ($again['replayed'] ?? false) === true && $bal() === '2000.00' && $ledger() === $l0 + 1, json_encode($again['replayed'] ?? null).' '.$bal());
summary();
