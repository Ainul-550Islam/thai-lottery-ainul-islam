<?php
// Frontend <-> backend CONTRACT check, done by the machine instead of by promise: every route name that the shipped Blade views use
// (route('x'), $r('x'), $keep('x'), $has('x'), Route::has('x')) must exist in YOUR router, and every '/api/v1/...' path that the shipped
// JS names must match a registered route. One line per dependency:
//   PASS     the route exists: the button / link / panel that uses it is connected
//   MISSING  the route does not exist: that link is a dead '#', or that feature is hidden (the line says which)
// Nothing is written to the database. Run it in your project:   php tools/verify/contract.php
require_once __DIR__.'/lib.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

$root = dirname(__DIR__, 2);

/** Routes whose absence hides a feature instead of leaving a dead link (the page degrades on purpose). */
$optional = [
    'api.v1.player.tickets.export' => 'the Download Tickets button is hidden',
    'api.v1.player.tickets.save' => 'Save ticket is hidden', 'api.v1.player.tickets.unsave' => 'Save ticket is hidden',
    'api.v1.player.tickets.share' => 'Share ticket is hidden', 'api.v1.player.tickets.unshare' => 'Share ticket is hidden',
    'shared.ticket.show' => 'a share link has no page to open',
    'notifications.index' => 'the bell is a plain button', 'account.grade' => 'the user menu loses Account Grade',
    'settings.index' => 'falls back to player.security', 'player.security' => 'the user menu loses Settings', 'logout' => 'the user menu loses Logout',
    'api.v1.glo.prize-check' => 'the Check any ticket widget has nothing to call',
];

$names = [];
$views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/resources/views', FilesystemIterator::SKIP_DOTS));
foreach ($views as $f) {
    if (! str_ends_with($f->getFilename(), '.blade.php')) {
        continue;
    }
    $src = (string) file_get_contents($f->getPathname());
    $src = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $src);
    preg_match_all('/(?:\broute|\$r|\$keep|\$has|\$link|Route::has)\(\s*\'([a-z0-9][a-z0-9_.-]*)\'/i', $src, $m);
    foreach ($m[1] as $n) {
        $names[$n][substr($f->getPathname(), strlen($root) + 1)] = true;
    }
}
ksort($names);

/** Either name satisfies the page (the Settings link tries settings.index first and player.security second). */
$either = ['settings.index' => 'player.security', 'player.security' => 'settings.index'];

foreach ($names as $name => $files) {
    $where = implode(', ', array_map(fn ($p) => basename($p, '.blade.php'), array_keys($files)));
    $has = Route::has($name) || (isset($either[$name]) && Route::has($either[$name]));
    check("route $name  (used by: $where)", $has, $has ? '' : 'MISSING -> '.($optional[$name] ?? 'a dead link in the page'));
}

// literal API paths in the JS must match a registered route (most endpoints reach the JS through data-* attributes filled from the routes above)
$paths = [];
foreach (glob($root.'/resources/js/*.js') ?: [] as $js) {
    preg_match_all('#[\'"`](/api/v1/[A-Za-z0-9_./{}-]+)#', (string) file_get_contents($js), $m);
    foreach ($m[1] as $p) {
        $paths[$p][basename($js)] = true;
    }
}
foreach ($paths as $p => $files) {
    $probe = preg_replace('/\{[^}]+\}/', 'X', $p);
    try {
        app('router')->getRoutes()->match(Request::create((string) $probe, 'GET'));
        $found = true;
    } catch (\Throwable) {
        $found = false;
    }
    check("JS path $p  (".implode(', ', array_keys($files)).')', $found, $found ? '' : 'MISSING -> the JS calls a URL no route answers');
}
if ($paths === []) {
    echo "(the shipped JS names no literal /api/v1 path: every endpoint comes from a data-* attribute filled by the routes above)\n";
}

summary();
