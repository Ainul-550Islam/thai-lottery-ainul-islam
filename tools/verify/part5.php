<?php
// bKash callback authentication: signed state, the callbackURL the gateway sends, and what a forged return can NOT do.
require __DIR__.'/lib.php';
use App\Models\{Deposit, User, Wallet};
use App\Services\Payment\ProviderCallbackState as S;
use Illuminate\Support\Facades\{DB, Http};

// --- the signed state itself ---
$tok = S::issue('bkash', 'DEP-1', 11, 22);
check('state: round trip returns reference, deposit and user', S::verify('bkash', $tok) === ['reference' => 'DEP-1', 'deposit_id' => 11, 'user_id' => 22]);
[$b, $sig] = explode('.', $tok);
check('state: a forged signature is refused', S::verify('bkash', $b.'.'.strrev($sig)) === null);
$evil = rtrim(strtr(base64_encode(json_encode(['g' => 'bkash', 'r' => 'DEP-OTHER', 'd' => 11, 'u' => 22, 'x' => time() + 999])), '+/', '-_'), '=');
check('state: a tampered payload with the old signature is refused', S::verify('bkash', $evil.'.'.$sig) === null);
check('state: an expired token is refused', S::verify('bkash', S::issue('bkash', 'DEP-1', 11, 22, -5)) === null);
check('state: a token for another gateway is refused', S::verify('nagad', $tok) === null);
check('state: garbage / empty / missing parts are refused', S::verify('bkash', 'x') === null && S::verify('bkash', '.') === null && S::verify('bkash', 'a.b.c') === null && S::verify('bkash', '') === null);

// --- the gateway puts a valid state into the callbackURL it sends to bKash ---
config(['payment.gateways.bkash.mode' => 'api', 'payment.gateways.bkash.enabled' => true, 'payment.gateways.bkash.sandbox' => true, 'payment.gateways.bkash.base_url' => 'https://bkash.test/v1',
        'payment.gateways.bkash.app_key' => 'k', 'payment.gateways.bkash.app_secret' => 's', 'payment.gateways.bkash.username' => 'u', 'payment.gateways.bkash.password' => 'p']);
$u = User::factory()->create(); $w = Wallet::factory()->create(['user_id' => $u->id, 'currency' => 'BDT']);
$dep = Deposit::query()->forceCreate(['user_id' => $u->id, 'wallet_id' => $w->id, 'amount' => '500.00', 'net_amount' => '500.00', 'fee' => '0.00', 'method' => 'bkash', 'currency' => 'BDT', 'status' => 'pending', 'reference_number' => 'DEP-BK-'.strtoupper(bin2hex(random_bytes(4)))]);
Http::fake([
    'bkash.test/v1/tokenized/checkout/token/grant' => Http::response(['statusCode' => '0000', 'statusMessage' => 'Successful', 'id_token' => 'tok', 'token_type' => 'Bearer', 'expires_in' => 3600], 200),
    'bkash.test/v1/tokenized/checkout/create' => Http::response(['statusCode' => '0000', 'statusMessage' => 'Successful', 'paymentID' => 'TR0011PAYID1', 'bkashURL' => 'https://pay.bkash.test/redirect/TR0011PAYID1', 'amount' => '500.00', 'currency' => 'BDT', 'merchantInvoiceNumber' => $dep->reference_number, 'transactionStatus' => 'Initiated'], 200),
    '*' => Http::response(['unexpected' => true], 500),
]);
try {
    $resp = app(\App\Services\Payment\PaymentGatewayManager::class)->driver('bkash')->initiateDeposit($dep->fresh());
    $createReq = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn ($r) => str_ends_with($r->url(), '/tokenized/checkout/create'));
    $cb = (string) ($createReq?->data()['callbackURL'] ?? '');
    check('initiateDeposit sent a create request with a callbackURL', $cb !== '', $cb);
    $path = parse_url($cb, PHP_URL_PATH); $query = parse_url($cb, PHP_URL_QUERY);
    check('callbackURL is /payments/bkash/callback/{state} with NO query string (bKash appends its own)', str_starts_with((string) $path, '/payments/bkash/callback/') && $query === null, $cb);
    $claims = S::verify('bkash', basename((string) $path));
    check('the state in the callbackURL verifies to THIS deposit and user', $claims === ['reference' => $dep->reference_number, 'deposit_id' => (int) $dep->id, 'user_id' => (int) $u->id], json_encode($claims));
} catch (\Throwable $e) { check('initiateDeposit with the signed callbackURL', false, get_class($e).': '.substr($e->getMessage(), 0, 220)); }

// --- what a forged / wrong return can NOT do: nothing is sent to bKash, nothing is credited ---
$state = S::issue('bkash', $dep->reference_number, (int) $dep->id, (int) $u->id);
$sent = fn () => collect(Http::recorded())->map(fn ($p) => $p[0]->url())->filter(fn ($x) => str_contains($x, '/execute') || str_contains($x, '/payment/status'))->count();
$before = $sent(); $bal = fn () => (string) DB::table('wallets')->where('id', $w->id)->value('balance');
$bal0 = $bal(); $loc = fn (array $r) => (string) ($r['res']->headers->get('Location') ?? '');
$hit = fn (string $uri) => (function () use ($uri) { global $app, $http; $app['auth']->forgetGuards(); $req = \Illuminate\Http\Request::create($uri, 'GET'); $res = $http->handle($req); $http->terminate($req, $res); return ['status' => $res->getStatusCode(), 'res' => $res]; })();
$r = $hit('/payments/bkash/callback/garbage?paymentID=TR0011PAYID1&status=success'); check('callback with a garbage state: 403', $r['status'] === 403, (string) $r['status']);
$r = $hit('/payments/bkash/callback/'.S::issue('bkash', $dep->reference_number, (int) $dep->id, (int) $u->id, -5).'?paymentID=TR0011PAYID1&status=success'); check('callback with an expired state: 403', $r['status'] === 403, (string) $r['status']);
$r = $hit('/payments/bkash/callback/'.S::issue('nagad', $dep->reference_number, (int) $dep->id, (int) $u->id).'?paymentID=TR0011PAYID1&status=success'); check('callback with another gateway\'s state: 403', $r['status'] === 403, (string) $r['status']);
$r = $hit("/payments/bkash/callback/$state?paymentID=TR0011PAYID1&status=cancel"); check('status=cancel -> redirect to the cancel page with the reference', $r['res']->isRedirect() && str_contains($loc($r), '/payment/cancel') && str_contains($loc($r), $dep->reference_number), $loc($r));
$r = $hit("/payments/bkash/callback/$state?paymentID=TR0011PAYID1&status=failure"); check('status=failure -> redirect to the failure page', $r['res']->isRedirect() && str_contains($loc($r), '/payment/failure'), $loc($r));
$r = $hit("/payments/bkash/callback/$state?status=success"); check('status=success without a paymentID -> failure page', $r['res']->isRedirect() && str_contains($loc($r), '/payment/failure'), $loc($r));
$other = User::factory()->create(); $r = $hit('/payments/bkash/callback/'.S::issue('bkash', $dep->reference_number, (int) $dep->id, (int) $other->id).'?paymentID=TR0011PAYID1&status=success');
check('a state for another user\'s id does not match the deposit -> failure page', $r['res']->isRedirect() && str_contains($loc($r), '/payment/failure'), $loc($r));
$r = $hit("/payments/bkash/callback/$state?paymentID=TR0011PAYID1&status=success");
check('valid state + success but NO original checkout recorded: refused to the failure page', $r['res']->isRedirect() && str_contains($loc($r), '/payment/failure'), $loc($r));
check('none of those callbacks made bKash execute or query a payment', $sent() === $before, 'execute/status calls: '.($sent() - $before));
check('and the wallet balance did not change', $bal() === $bal0, $bal0.' -> '.$bal());
$gen = api('POST', '/api/v1/payments/webhook/bkash', ['paymentID' => 'TR0011PAYID1', 'merchantInvoiceNumber' => $dep->reference_number, 'transactionStatus' => 'Completed', 'amount' => '500.00']);
echo 'generic webhook ingress for bkash -> HTTP '.$gen['status'].' '.substr($gen['body'], 0, 160)."\n";
check('the generic bKash webhook ingress stays closed (never credits)', $bal() === $bal0 && $sent() === $before, '');
summary();
