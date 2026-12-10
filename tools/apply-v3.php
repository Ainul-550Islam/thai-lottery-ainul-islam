<?php

declare(strict_types=1);

/**
 * v3 patcher: registers the ticket CSV export route (GET /api/v1/player/tickets/export).
 *   php tools/apply-v3.php [--dry-run] [--root=DIR]
 * Run it AFTER the v3 files have been unzipped over the project and after tools/apply.sh (v1) has registered the ticket
 * API. Idempotent. Every anchor is located BEFORE anything is written (a mismatch changes nothing and names the file),
 * line endings are kept, each changed file is copied to <file>.bak-apply3, PHP files are linted afterwards and every
 * backup is restored if a lint fails.
 */

$dry = in_array('--dry-run', $argv, true);
$root = getcwd();
foreach ($argv as $a) {
    if (str_starts_with($a, '--root=')) {
        $root = substr($a, 7);
    }
}
$root = rtrim((string) $root, '/\\');

/** @var array<string, string> $writes path => new content */
$writes = [];
$notes = [];
$errors = [];

$read = static fn (string $rel): ?string => is_file("$root/$rel") ? (string) file_get_contents("$root/$rel") : null;
$eol = static fn (string $s): string => substr_count($s, "\r\n") * 2 > substr_count($s, "\n") ? "\r\n" : "\n"; // CRLF only when most lines are CRLF

// 0. the v3 files must already be in the project: a route to a missing method fails only when somebody clicks ---------
$controller = $read('app/Http/Controllers/Api/V1/PlayerTicketCenterController.php');
if ($controller === null || ! str_contains($controller, 'function export(')) {
    $errors[] = 'app/Http/Controllers/Api/V1/PlayerTicketCenterController.php has no export() method: unzip the v3 bundle over the project first';
}
foreach ([
    'app/Services/Player/TicketCenter/TicketCenterCsv.php',
    'app/Services/Player/TicketCenter/TicketCenterSearch.php',
    'app/Services/Player/Shell/VipTierResolver.php',
    'app/Services/Player/Shell/SidebarPromoResolver.php',
    'app/Services/Player/Shell/ShellViewData.php',
    'config/vip.php',
    'config/promotions.php',
] as $must) {
    if (! is_file("$root/$must")) {
        $errors[] = "$must is missing: unzip the v3 bundle over the project first";
    }
}

// 1. routes/api.php: api.v1.player.tickets.export, BEFORE the {ticket} route ----------------------------------------
$f = 'routes/api.php';
$s = $read($f);
if ($s === null) {
    $errors[] = "$f is missing";
} elseif (str_contains($s, "->name('api.v1.player.tickets.export')")) {
    $notes[] = "$f: api.v1.player.tickets.export already present";
} elseif (preg_match('/^([ \t]*)Route::get\(\'\/v1\/player\/tickets\/\{ticket\}\'/m', $s, $m, PREG_OFFSET_CAPTURE)) {
    $line = $m[1][0]."Route::get('/v1/player/tickets/export', [\\App\\Http\\Controllers\\Api\\V1\\PlayerTicketCenterController::class, 'export'])->middleware('throttle:20,1')->name('api.v1.player.tickets.export');".$eol($s);
    $writes[$f] = substr($s, 0, $m[0][1]).$line.substr($s, $m[0][1]);
    $notes[] = "$f: adds GET /v1/player/tickets/export (api.v1.player.tickets.export) before the {ticket} route, whose pattern would otherwise swallow the word \"export\"";
} else {
    $errors[] = "$f: anchor not found (the /v1/player/tickets/{ticket} route: run tools/apply.sh first)";
}

$notes[] = '[manual] config/vip.php and config/promotions.php ship EMPTY on purpose: no VIP tier and no promo card appear until you define real ones there';

foreach ($notes as $n) {
    echo "  $n\n";
}
if ($errors !== []) {
    foreach ($errors as $e) {
        fwrite(STDERR, "ERROR $e\n");
    }
    fwrite(STDERR, "Nothing was written.\n");
    exit(1);
}
if ($dry || $writes === []) {
    echo $dry ? "Dry run: nothing written.\n" : "Nothing to change.\n";
    exit(0);
}

$backed = [];
foreach ($writes as $rel => $content) {
    $path = "$root/$rel";
    if (! is_file("$path.bak-apply3")) {
        copy($path, "$path.bak-apply3");
    }
    $backed[] = $rel;
    file_put_contents($path, $content);
}
$bad = [];
foreach ($writes as $rel => $_) {
    if (str_ends_with($rel, '.php')) {
        $out = [];
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg("$root/$rel").' 2>&1', $out, $code);
        if ($code !== 0) {
            $bad[] = $rel;
        }
    }
}
if ($bad !== []) {
    foreach ($backed as $rel) {
        copy("$root/$rel.bak-apply3", "$root/$rel");
    }
    fwrite(STDERR, 'Lint failed for '.implode(', ', $bad).". Every file was restored from its .bak-apply3 copy.\n");
    exit(1);
}
echo 'Applied: '.implode(', ', array_keys($writes)).".\n";
