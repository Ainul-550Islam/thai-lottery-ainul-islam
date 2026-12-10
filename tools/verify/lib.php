<?php
// Verification harness: boots the REAL app (real kernel, real MySQL) and records PASS/FAIL per check.
use Illuminate\Http\Request;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
// SAFETY: these scripts create users, tickets and draws. Run them only against a throw-away test database.
if (! in_array((string) env('APP_ENV'), ['local', 'testing'], true) || ! str_contains((string) config('database.connections.'.config('database.default').'.database'), 'test')) {
    fwrite(STDERR, "Refusing to run: needs APP_ENV=local|testing and a database whose name contains 'test'.\n");
    exit(2);
}
\Illuminate\Support\Facades\Cache::flush(); // rate limiters live in the cache; start every run clean

$GLOBALS['__results'] = [];
$GLOBALS['__guard'] = $app['config']->get('auth.defaults.guard'); // shouldUse() overwrites this config key, so remember the real default once

function check(string $name, bool $ok, string $detail = ''): void
{
    $GLOBALS['__results'][] = [$name, $ok, $detail];
    echo ($ok ? 'PASS ' : 'FAIL ').$name.($detail !== '' ? '  -- '.$detail : '')."\n";
}

function summary(): void
{
    $r = $GLOBALS['__results'];
    $fail = array_filter($r, fn ($x) => ! $x[1]);
    echo "\n".count($r).' checks, '.count($r) - count($fail).' passed, '.count($fail)." failed\n";
}

function api(string $method, string $uri, ?array $json = null, ?string $token = null, array $headers = []): array
{
    global $app, $http;
    $app['auth']->forgetGuards();
    $app['auth']->shouldUse($GLOBALS['__guard']); // a real request starts with the default guard; Sanctum's middleware changes it for the rest of the process
    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
    foreach ($headers as $k => $v) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
    }
    if ($token) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
    }
    $req = Request::create($uri, $method, [], [], [], $server, $json !== null ? json_encode($json) : null);
    $res = $http->handle($req);
    $http->terminate($req, $res);

    return ['status' => $res->getStatusCode(), 'json' => json_decode($res->getContent(), true), 'body' => $res->getContent(), 'headers' => $res->headers];
}
