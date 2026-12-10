<?php

declare(strict_types=1);

/**
 * Registers the routes of the Save / Share add-on:
 *   routes/api.php  POST|DELETE /v1/player/tickets/{ticket}/save    api.v1.player.tickets.save | .unsave
 *                   POST|DELETE /v1/player/tickets/{ticket}/share   api.v1.player.tickets.share | .unshare
 *   routes/web.php  GET /s/{token}   shared.ticket.show   (PUBLIC: it is added OUTSIDE every auth group, at the end of the file)
 *
 *   php tools/apply-missing.php [--dry-run] [--root=DIR]
 *
 * Run it after the backend "missing" files and the frontend views are in the project, after tools/apply-v3.php (the API routes go right
 * after the export route), and run `php artisan migrate` for the two new tables. Idempotent. Every anchor is located BEFORE anything is
 * written (a mismatch changes nothing and names the file), line endings are kept, each changed file is copied to <file>.bak-apply-missing,
 * PHP files are linted afterwards and every backup is restored if a lint fails.
 */

$dry = in_array('--dry-run', $argv, true);
$root = getcwd();
foreach ($argv as $a) {
    if (str_starts_with($a, '--root=')) {
        $root = substr($a, 7);
    }
}
$root = rtrim((string) $root, '/\\');

/** @var array<string, string> $writes */
$writes = [];
$notes = [];
$errors = [];

$read = static fn (string $rel): ?string => is_file("$root/$rel") ? (string) file_get_contents("$root/$rel") : null;
$eol = static fn (string $s): string => substr_count($s, "\r\n") * 2 > substr_count($s, "\n") ? "\r\n" : "\n";

// 0. everything the routes point at must already be there: a route to a missing class or view fails only when somebody clicks ----
foreach ([
    'app/Http/Controllers/Api/V1/PlayerTicketSaveController.php',
    'app/Http/Controllers/Api/V1/PlayerTicketShareController.php',
    'app/Http/Controllers/Shared/SharedTicketController.php',
    'app/Http/Requests/Api/V1/PlayerTicketShareRequest.php',
    'app/Services/Player/TicketCenter/TicketShareService.php',
    'app/Services/Player/TicketCenter/TicketSaveService.php',
    'app/Services/Player/TicketCenter/TicketKeepState.php',
    'app/Models/TicketShareLink.php',
    'app/Models/TicketSave.php',
    'config/ticket_sharing.php',
    'database/migrations/2026_12_08_000001_create_ticket_share_links_table.php',
    'database/migrations/2026_12_08_000002_create_ticket_saves_table.php',
] as $must) {
    if (! is_file("$root/$must")) {
        $errors[] = "$must is missing: unzip the backend 'missing' folder over the project first";
    }
}
foreach (['resources/views/shared/ticket.blade.php', 'resources/views/shared/gone.blade.php', 'resources/views/shared/partials/style.blade.php'] as $must) {
    if (! is_file("$root/$must")) {
        $errors[] = "$must is missing: unzip the frontend zip over the project first (the public share page needs it)";
    }
}

// 1. routes/api.php: right after the export route -------------------------------------------------------------------------
$f = 'routes/api.php';
$s = $read($f);
if ($s === null) {
    $errors[] = "$f is missing";
} elseif (str_contains($s, "->name('api.v1.player.tickets.share')")) {
    $notes[] = "$f: the save / share routes are already present";
} elseif (preg_match('/^([ \t]*)Route::get\(\'\/v1\/player\/tickets\/export\'[^\r\n]*->name\(\'api\.v1\.player\.tickets\.export\'\);[ \t]*\r?\n/m', $s, $m, PREG_OFFSET_CAPTURE)) {
    $ind = $m[1][0];
    $nl = $eol($s);
    $ctl = '\\App\\Http\\Controllers\\Api\\V1\\';
    $block = implode($nl, [
        $ind."Route::post('/v1/player/tickets/{ticket}/save', [{$ctl}PlayerTicketSaveController::class, 'store'])",
        $ind."    ->where('ticket', '[A-Za-z0-9._-]+')->name('api.v1.player.tickets.save');",
        $ind."Route::delete('/v1/player/tickets/{ticket}/save', [{$ctl}PlayerTicketSaveController::class, 'destroy'])",
        $ind."    ->where('ticket', '[A-Za-z0-9._-]+')->name('api.v1.player.tickets.unsave');",
        $ind."Route::post('/v1/player/tickets/{ticket}/share', [{$ctl}PlayerTicketShareController::class, 'store'])",
        $ind."    ->where('ticket', '[A-Za-z0-9._-]+')->middleware('throttle:20,1')->name('api.v1.player.tickets.share');",
        $ind."Route::delete('/v1/player/tickets/{ticket}/share', [{$ctl}PlayerTicketShareController::class, 'destroy'])",
        $ind."    ->where('ticket', '[A-Za-z0-9._-]+')->name('api.v1.player.tickets.unshare');",
    ]).$nl;
    $at = $m[0][1] + strlen($m[0][0]);
    $writes[$f] = substr($s, 0, $at).$block.substr($s, $at);
    $notes[] = "$f: adds POST/DELETE .../tickets/{ticket}/save and .../share after the export route";
} else {
    $errors[] = "$f: anchor not found (the api.v1.player.tickets.export route: run tools/apply-v3.php first)";
}

// 2. routes/web.php: the PUBLIC share page, outside every auth group (appended at the end) ---------------------------------
$f = 'routes/web.php';
$s = $read($f);
if ($s === null) {
    $errors[] = "$f is missing";
} elseif (str_contains($s, "->name('shared.ticket.show')")) {
    $notes[] = "$f: shared.ticket.show is already present";
} elseif (! str_contains($s, 'Route::')) {
    $errors[] = "$f: does not look like a routes file (no Route:: call)";
} else {
    $nl = $eol($s);
    $tail = $nl.'// v4: public, read-only page of a ticket share link (no login). Added outside every auth group on purpose.'.$nl
        ."Route::get('/s/{token}', [\\App\\Http\\Controllers\\Shared\\SharedTicketController::class, 'show'])".$nl
        ."    ->where('token', '[A-Za-z0-9_-]{43}')->middleware('throttle:60,1')->name('shared.ticket.show');".$nl;
    $writes[$f] = rtrim($s, "\r\n").$nl.$tail;
    $notes[] = "$f: appends GET /s/{token} (shared.ticket.show), public";
}

$notes[] = '[manual] php artisan migrate   (creates ticket_share_links and ticket_saves; the existing ticket_shares / glo_saved_tickets are not touched)';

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
    if (! is_file("$path.bak-apply-missing")) {
        copy($path, "$path.bak-apply-missing");
    }
    $backed[] = $rel;
    file_put_contents($path, $content);
}
$bad = [];
foreach ($writes as $rel => $_) {
    $out = [];
    exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg("$root/$rel").' 2>&1', $out, $code);
    if ($code !== 0) {
        $bad[] = $rel;
    }
}
if ($bad !== []) {
    foreach ($backed as $rel) {
        copy("$root/$rel.bak-apply-missing", "$root/$rel");
    }
    fwrite(STDERR, 'Lint failed for '.implode(', ', $bad).". Every file was restored from its .bak-apply-missing copy.\n");
    exit(1);
}
echo 'Applied: '.implode(', ', array_keys($writes)).".\n";
