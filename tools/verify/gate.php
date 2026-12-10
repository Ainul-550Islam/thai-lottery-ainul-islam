<?php
require __DIR__.'/lib.php';
use App\Models\User; use Illuminate\Http\Request;
$u = User::factory()->create(); $tok = $u->createToken('t')->plainTextToken;
$req = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'verify']);
try { app(\App\Services\Legal\AgeVerificationService::class)->attest($u, $req, '1990-01-01', 'account_settings'); } catch (\Throwable $e) { echo 'age attest failed: '.get_class($e).': '.substr($e->getMessage(), 0, 120)."\n"; }
echo 'age eligible: ', var_export(app(\App\Services\Legal\AgeVerificationService::class)->isEligible($u->fresh()), true), "\n";
try { app(\App\Services\Legal\ConsentService::class)->acceptCurrentDocuments($u, $req); } catch (\Throwable $e) { echo 'consent failed: '.get_class($e).': '.substr($e->getMessage(), 0, 120)."\n"; }
echo 'legal current: ', var_export(app(\App\Services\Legal\ConsentService::class)->hasCurrentAcceptance($u->fresh()), true), "\n";
$names = (array) config('real_money.guarded_routes'); echo 'guarded route names in config: ', count($names), "\n";
$routes = [];
foreach ($names as $n) { $r = app('router')->getRoutes()->getByName($n); if ($r && ! str_contains($r->uri(), '{')) { $routes[$n] = [$r->methods()[0] === 'GET' ? 'POST' : $r->methods()[0], '/'.$r->uri()]; } }
$gate = fn (array $r) => in_array($r['json']['error']['code'] ?? '', ['real_money_not_licensed', 'real_money_license_invalid', 'real_money_disabled', 'real_money_unavailable'], true) || str_contains((string) ($r['json']['error']['code'] ?? ''), 'real_money') || str_contains((string) ($r['json']['error']['code'] ?? ''), 'licen');
$scenarios = ['A: REAL_MONEY_ENABLED off' => ['enabled' => false, 'license' => null], 'B: on, NO licence' => ['enabled' => true, 'license' => null], 'C: on, licence + country TH' => ['enabled' => true, 'license' => ['issuer' => 'Test Licensing Authority', 'scope' => 'thai-lottery-betting', 'expiry' => date('Y-m-d', strtotime('+1 year')), 'countries' => 'TH', 'signature' => 'test-signature']]];
$sample = array_slice($routes, 0, 12, true);
foreach ($scenarios as $label => $sc) {
    config(['real_money.enabled' => $sc['enabled'], 'real_money.license' => $sc['license'] ?? ['issuer' => '', 'scope' => '', 'expiry' => '', 'countries' => '', 'signature' => ''], 'real_money.authorized_countries' => $sc['license'] ? ['TH'] : []]);
    $out = [];
    foreach ($sample as $n => [$m, $uri]) { Cache::flush(); $r = api($m, $uri, [], $tok); $out[] = $r['status'].(($r['json']['error']['code'] ?? null) ? ':'.$r['json']['error']['code'] : ''); }
    $codes = array_count_values($out); arsort($codes);
    echo "\n$label  (".count($sample)." guarded routes without URL params)\n  "; foreach ($codes as $c => $k) echo "$k x $c   "; echo "\n";
}
