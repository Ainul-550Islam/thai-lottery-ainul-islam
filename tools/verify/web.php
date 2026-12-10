<?php
// Web harness: real session login through POST /login (real CSRF, real cookies), Vite stubbed (no build manifest in the sandbox).
require __DIR__.'/lib.php';
use Illuminate\Http\Request;

$app->singleton(\Illuminate\Foundation\Vite::class, fn () => new class extends \Illuminate\Foundation\Vite {
    public function __invoke($entrypoints, $buildDirectory = null) { return new \Illuminate\Support\HtmlString('<!--vite:'.implode(',', (array) $entrypoints).'-->'); }
    public function __call($m, $p) { return ''; }
    public function __toString(): string { return ''; }
    public function useCspNonce($nonce = null) { return $nonce ?? 'n'; }
    public function cspNonce() { return null; }
});

config(['auth_security.captcha.enabled' => false]); // test environment only: the login captcha cannot be answered by a script
$GLOBALS['jar'] = [];
function web(string $method, string $uri, array $data = [], array $headers = [], bool $json = false): array
{
    global $app, $http;
    $app['auth']->forgetGuards();
    $app['auth']->shouldUse($GLOBALS['__guard']);
    $app['session.store']->flush(); // a new request must not inherit the previous request's in-memory session attributes (the real cookie still restores the persisted session) // a real request starts with the default guard; Sanctum's middleware changes it for the rest of the process
    $server = ['HTTP_ACCEPT' => $json ? 'application/json' : 'text/html', 'HTTP_REFERER' => 'http://localhost/dashboard', 'HTTP_ORIGIN' => 'http://localhost'];
    foreach ($headers as $k => $v) { $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v; }
    $content = null;
    if ($json) { $server['CONTENT_TYPE'] = 'application/json'; $content = json_encode($data); $data = []; }
    $req = Request::create($uri, $method, $data, $GLOBALS['jar'], [], $server, $content);
    $res = $http->handle($req); $http->terminate($req, $res);
    foreach ($res->headers->getCookies() as $c) {
        if ($c->getExpiresTime() !== 0 && $c->getExpiresTime() < time()) { unset($GLOBALS['jar'][$c->getName()]); } else { $GLOBALS['jar'][$c->getName()] = $c->getValue(); }
    }
    return ['status' => $res->getStatusCode(), 'body' => $res->getContent(), 'loc' => $res->headers->get('Location'), 'type' => (string) $res->headers->get('Content-Type'), 'res' => $res];
}
function login(\App\Models\User $u): bool
{
    $g = web('GET', '/login');
    $xsrf = $GLOBALS['jar']['XSRF-TOKEN'] ?? '';
    $p = web('POST', '/login', ['login' => $u->email, 'password' => 'password'], ['X-XSRF-TOKEN' => $xsrf]);
    echo "login: GET /login={$g['status']}  POST /login={$p['status']} -> ".($p['loc'] ?? '-')."\n";
    return $p['status'] === 302 && ! str_contains((string) $p['loc'], '/login');
}
function csrfFrom(string $html): string { return preg_match('/<meta name="csrf-token" content="([^"]+)"/', $html, $m) ? $m[1] : ''; }
