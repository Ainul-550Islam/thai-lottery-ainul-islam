<?php
// Nagad API mode against a LOCAL simulation of the documented protocol (real RSA keys, real envelope): nothing contacts Nagad.
require __DIR__.'/lib.php';
use App\Models\{Deposit, User, Wallet};
use App\Services\Payment\Nagad\{NagadCheckout, NagadCheckoutClient, NagadCheckoutException};
use App\Services\Payment\ProviderCallbackState as S;
use Illuminate\Support\Facades\{DB, Http};

$mk = function () { $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]); openssl_pkey_export($k, $priv); return [$priv, openssl_pkey_get_details($k)['key']]; };
[$pgPriv, $pgPub] = $mk(); [$mPriv, $mPub] = $mk(); [$otherPriv, $otherPub] = $mk();
config(['payment.gateways.nagad.mode' => 'api', 'payment.gateways.nagad.enabled' => true, 'payment.gateways.nagad.sandbox' => true, 'payment.gateways.nagad.base_url' => 'https://nagad.test/api/dfs',
        'payment.gateways.nagad.merchant_id' => 'MERCH001', 'payment.gateways.nagad.private_key' => $mPriv, 'payment.gateways.nagad.public_key' => $pgPub]);

$seen = ['init_ok' => false, 'complete_ok' => false, 'verify_calls' => 0, 'callback' => null, 'headers' => [], 'order' => null, 'mode' => 'good'];
$enc = fn (string $plain, string $pubPem) => (function () use ($plain, $pubPem) { openssl_public_encrypt($plain, $o, openssl_pkey_get_public($pubPem), OPENSSL_PKCS1_PADDING); return base64_encode($o); })();
$sig = fn (string $plain, string $privPem) => (function () use ($plain, $privPem) { openssl_sign($plain, $s, openssl_pkey_get_private($privPem), OPENSSL_ALGO_SHA256); return base64_encode($s); })();
$open = function (array $body) use ($pgPriv, $mPub) { openssl_private_decrypt(base64_decode($body['sensitiveData']), $plain, openssl_pkey_get_private($pgPriv), OPENSSL_PKCS1_PADDING); $ok = openssl_verify((string) $plain, base64_decode($body['signature']), openssl_pkey_get_public($mPub), OPENSSL_ALGO_SHA256) === 1; return [json_decode((string) $plain, true), $ok]; };
Http::fake(function ($request) use (&$seen, $enc, $sig, $open, $pgPriv, $mPub, $otherPub) {
    $url = $request->url(); $seen['headers'] = $request->headers();
    if (str_contains($url, '/check-out/initialize/MERCH001/')) {
        [$d, $ok] = $open($request->data()); $seen['init_ok'] = $ok && ($d['merchantId'] ?? '') === 'MERCH001' && str_ends_with($url, '/'.($d['orderId'] ?? '?')) && preg_match('/^\d{14}$/', (string) ($d['datetime'] ?? '')) === 1; $seen['order'] = $d['orderId'] ?? null;
        $plain = json_encode(['paymentReferenceId' => 'NGDREF0001', 'challenge' => 'challenge-from-pg', 'acceptDateTime' => date('YmdHis')]);
        $to = $seen['mode'] === 'wrongkey' ? $otherPub : $mPub;
        return Http::response(['sensitiveData' => $enc($plain, $to), 'signature' => $seen['mode'] === 'badsig' ? $sig('tampered', $pgPriv) : ($seen['mode'] === 'unsigned' ? '' : $sig($plain, $pgPriv)), 'status' => 'Success'], 200);
    }
    if (str_contains($url, '/check-out/complete/NGDREF0001')) {
        [$d, $ok] = $open($request->data()); $seen['complete_ok'] = $ok && ($d['challenge'] ?? '') === 'challenge-from-pg' && ($d['currencyCode'] ?? '') === '050' && ($d['merchantId'] ?? '') === 'MERCH001'; $seen['callback'] = $request->data()['merchantCallbackURL'] ?? null; $seen['amount'] = $d['amount'] ?? null;
        return Http::response(['status' => 'Success', 'callBackUrl' => 'https://pay.nagad.test/checkout/NGDREF0001'], 200);
    }
    if (str_contains($url, '/verify/payment/NGDREF0001')) { $seen['verify_calls']++; return Http::response(['merchantId' => 'MERCH001', 'orderId' => $seen['order'], 'paymentRefId' => 'NGDREF0001', 'amount' => '500.00', 'status' => 'Success', 'statusCode' => '000', 'issuerPaymentRefNo' => 'ISS123'], 200); }
    return Http::response(['unexpected' => $url], 500);
});

// ---- the client against the simulated protocol ----
$client = new NagadCheckoutClient('https://nagad.test/api/dfs', 'MERCH001', $mPriv, $pgPub);
$init = $client->initialize('DP20261130ABC', '203.0.113.9');
check('initialize: the server could decrypt sensitiveData with the PG key and the merchant signature verified', $seen['init_ok'] === true);
check('initialize: returns the PG paymentReferenceId and challenge (decrypted with the merchant key)', $init === ['paymentReferenceId' => 'NGDREF0001', 'challenge' => 'challenge-from-pg'], json_encode($init));
check('initialize: sends the version / IP / client-type headers', ($seen['headers']['X-KM-Api-Version'][0] ?? '') === 'v-0.2.0' && ($seen['headers']['X-KM-IP-V4'][0] ?? '') === '203.0.113.9' && ($seen['headers']['X-KM-Client-Type'][0] ?? '') === 'PC_WEB');
$done = $client->complete('NGDREF0001', 'DP20261130ABC', '500.00', $init['challenge'], 'https://m.test/cb', '203.0.113.9', ['reference' => 'DP-1']);
check('complete: challenge, currency 050 and merchant verified by the server; returns the customer URL', $seen['complete_ok'] === true && $done === ['callBackUrl' => 'https://pay.nagad.test/checkout/NGDREF0001'], json_encode($done));
try { $client->complete('NGDREF0001', 'X', '500', 'c', 'https://m.test/cb', '1.1.1.1'); check('complete: an amount that is not 2-decimal text is refused before any request', false); } catch (NagadCheckoutException $e) { check('complete: an amount that is not 2-decimal text is refused before any request', $e->reason === 'amount_format'); }
$seen['mode'] = 'badsig'; try { $client->initialize('DP20261130ABC', '1.1.1.1'); check('an answer whose PG signature does not verify is rejected', false); } catch (NagadCheckoutException $e) { check('an answer whose PG signature does not verify is rejected', $e->reason === 'answer_signature_invalid', $e->reason); }
$seen['mode'] = 'wrongkey'; try { $client->initialize('DP20261130ABC', '1.1.1.1'); check('an answer not encrypted to the merchant key is rejected', false); } catch (NagadCheckoutException $e) { check('an answer not encrypted to the merchant key is rejected (decrypt fails, or OpenSSL 3.2 implicit rejection yields garbage that the signature check refuses)', in_array($e->reason, ['decrypt_failed', 'answer_signature_invalid'], true), $e->reason); }
$seen['mode'] = 'unsigned'; try { $client->initialize('DP20261130ABC', '1.1.1.1'); check('an unsigned PG answer is rejected', false); } catch (NagadCheckoutException $e) { check('an unsigned PG answer is rejected', $e->reason === 'answer_unsigned', $e->reason); }
$seen['mode'] = 'good';
check('PEM and the bare base64 DER form of the keys both work', (function () use ($mPriv, $pgPub) { $strip = fn (string $pem) => preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem); $c = new NagadCheckoutClient('https://nagad.test/api/dfs', 'MERCH001', $strip($mPriv), $strip($pgPub)); return $c->initialize('DP20261130ABC', '1.1.1.1')['paymentReferenceId'] === 'NGDREF0001'; })());
check('orderIdFor keeps letters and digits only', NagadCheckout::orderIdFor('DP-20261130-ab12') === 'DP20261130AB12');

// ---- the gateway in API mode (real driver, real Deposit row) ----
$u = User::factory()->create(); $w = Wallet::factory()->create(['user_id' => $u->id, 'currency' => 'BDT']);
$dep = Deposit::query()->forceCreate(['user_id' => $u->id, 'wallet_id' => $w->id, 'amount' => '500.00', 'net_amount' => '500.00', 'fee' => '0.00', 'method' => 'nagad', 'currency' => 'BDT', 'status' => 'pending', 'reference_number' => 'DP-20261130-'.strtoupper(bin2hex(random_bytes(4)))]);
try {
    $resp = app(\App\Services\Payment\PaymentGatewayManager::class)->driver('nagad')->initiateDeposit($dep->fresh());
    check('gateway API mode: redirect to Nagad with the PG paymentReferenceId as providerReference', $resp->successful && $resp->redirectUrl === 'https://pay.nagad.test/checkout/NGDREF0001' && $resp->providerReference === 'NGDREF0001', json_encode([$resp->successful, $resp->redirectUrl, $resp->providerReference]));
    check('gateway: Nagad was given the alphanumeric order id and a 2-decimal amount', $seen['order'] === NagadCheckout::orderIdFor($dep->reference_number) && $seen['amount'] === '500.00', json_encode([$seen['order'], $seen['amount']]));
    $path = (string) parse_url((string) $seen['callback'], PHP_URL_PATH);
    check('gateway: merchantCallbackURL is /payments/nagad/callback/{state} with a state that verifies to this deposit', str_starts_with($path, '/payments/nagad/callback/') && S::verify('nagad', basename($path)) === ['reference' => $dep->reference_number, 'deposit_id' => (int) $dep->id, 'user_id' => (int) $u->id], (string) $seen['callback']);
} catch (\Throwable $e) { check('gateway API mode', false, get_class($e).': '.substr($e->getMessage(), 0, 240)); }
config(['payment.gateways.nagad.private_key' => '']);
$bad = app(\App\Services\Payment\PaymentGatewayManager::class)->driver('nagad')->initiateDeposit($dep->fresh());
check('gateway: missing merchant keys fail closed (no request, no redirect)', $bad->successful === false);
config(['payment.gateways.nagad.private_key' => $mPriv]);

// ---- the callback: forged / wrong returns do nothing ----
$state = S::issue('nagad', $dep->reference_number, (int) $dep->id, (int) $u->id); $order = NagadCheckout::orderIdFor($dep->reference_number);
$bal = fn () => (string) DB::table('wallets')->where('id', $w->id)->value('balance'); $bal0 = $bal(); $v0 = $seen['verify_calls'];
$hit = fn (string $uri) => (function () use ($uri) { global $app, $http; $app['auth']->forgetGuards(); $req = \Illuminate\Http\Request::create($uri, 'GET'); $res = $http->handle($req); $http->terminate($req, $res); return $res; })();
$loc = fn ($r) => (string) $r->headers->get('Location');
check('callback: garbage state 403', $hit('/payments/nagad/callback/garbage?payment_ref_id=NGDREF0001&status=Success')->getStatusCode() === 403);
check('callback: expired state 403', $hit('/payments/nagad/callback/'.S::issue('nagad', $dep->reference_number, (int) $dep->id, (int) $u->id, -5).'?payment_ref_id=NGDREF0001&status=Success')->getStatusCode() === 403);
check('callback: a bKash state does not open the Nagad callback (403)', $hit('/payments/nagad/callback/'.S::issue('bkash', $dep->reference_number, (int) $dep->id, (int) $u->id).'?payment_ref_id=NGDREF0001&status=Success')->getStatusCode() === 403);
$r = $hit("/payments/nagad/callback/$state?payment_ref_id=NGDREF0001&status=Aborted&order_id=$order"); check('callback: Aborted -> cancel page with the reference', $r->isRedirect() && str_contains($loc($r), '/payment/cancel') && str_contains($loc($r), $dep->reference_number), $loc($r));
$r = $hit("/payments/nagad/callback/$state?payment_ref_id=NGDREF0001&status=Failed&order_id=$order"); check('callback: Failed -> failure page', $r->isRedirect() && str_contains($loc($r), '/payment/failure'), $loc($r));
$r = $hit("/payments/nagad/callback/$state?status=Success&order_id=$order"); check('callback: Success without payment_ref_id -> failure page', $r->isRedirect() && str_contains($loc($r), '/payment/failure'));
$r = $hit("/payments/nagad/callback/$state?payment_ref_id=NGDREF0001&status=Success&order_id=SOMETHINGELSE"); check('callback: an order_id that is not this deposit\'s -> failure page', $r->isRedirect() && str_contains($loc($r), '/payment/failure'));
$o = User::factory()->create(); $r = $hit('/payments/nagad/callback/'.S::issue('nagad', $dep->reference_number, (int) $dep->id, (int) $o->id)."?payment_ref_id=NGDREF0001&status=Success&order_id=$order"); check('callback: a state for another user does not match the deposit -> failure page', $r->isRedirect() && str_contains($loc($r), '/payment/failure'));
$r = $hit("/payments/nagad/callback/$state?payment_ref_id=NGDREF0001&status=Success&order_id=$order"); check('callback: valid state + Success but NO recorded original checkout -> refused to the failure page', $r->isRedirect() && str_contains($loc($r), '/payment/failure'), $loc($r));
check('none of those returns made a verify request to Nagad, and the wallet did not move', $seen['verify_calls'] === $v0 && $bal() === $bal0, "verify calls: ".($seen['verify_calls'] - $v0).'; '.$bal0.' -> '.$bal());
$gen = api('POST', '/api/v1/payments/webhook/nagad', ['payment_ref_id' => 'NGDREF0001', 'status' => 'Success']);
check('the generic Nagad webhook ingress stays closed', in_array($gen['status'], [400, 401, 403, 422], true) && $bal() === $bal0, 'HTTP '.$gen['status'].' '.substr($gen['body'], 0, 120));
summary();
