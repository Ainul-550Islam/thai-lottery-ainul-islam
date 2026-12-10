<?php

declare(strict_types=1);

/**
 * apply.php - wires this bundle into an existing thai-lottery project.
 *
 *   php tools/apply.php            apply
 *   php tools/apply.php --dry-run  show what would change, write nothing
 *   php tools/apply.php --root=DIR use DIR as the project root (default: the folder above tools/)
 *
 * Run it AFTER extracting the zip over the project root (the new PHP files must be in place first).
 *
 *   routes/api.php               + PlayerTicketCenterController import and the two api.v1.player.tickets* routes
 *   routes/web.php               + TicketCenterController import and the player.tickets.* page routes
 *   vite.config.*                + the four gold-shell / gold-tickets inputs
 *   bootstrap/app.php            + GuardRealMoneyRoutes in the `web` and `api` middleware groups (the licence gate)
 *   config/real_money.php        guarded_routes: the 8 old names (4 of which matched no route) -> the 30 real money routes
 *                                and the header comment that described a gate that was not wired
 *   config/operations_readiness.php   payment.promptpay lane describes the real driver, stale otp.account lane removed
 *   resources/views/player/dashboard-gold.blade.php   two dead route names (wallet.conversion.index, support.portal) -> the real ones,
 *                                edited in place (that view is not in the zip)
 *
 * Safety: idempotent; every anchor is located in memory BEFORE anything is written (a mismatch changes nothing and
 * says which file); line endings are preserved per file; each changed file is first copied to <file>.bak-apply
 * (once); every changed PHP file is linted afterwards and on any failure all files are restored from the backups.
 */

$args = array_slice($argv, 1);
$dryRun = in_array('--dry-run', $args, true);
$root = dirname(__DIR__);
foreach ($args as $a) {
    if (str_starts_with($a, '--root=')) {
        $root = rtrim(substr($a, 7), '/\\');
    }
}

function say(string $m): void
{
    fwrite(STDOUT, $m.PHP_EOL);
}

function fail(string $m): never
{
    fwrite(STDERR, 'ERROR: '.$m.PHP_EOL);
    exit(1);
}

/** The dominant line ending of a file. */
function eol_of(string $src): string
{
    $crlf = substr_count($src, "\r\n");
    $lf = substr_count($src, "\n") - $crlf;

    return $crlf > $lf ? "\r\n" : "\n";
}

/**
 * Insert $lines (without line endings) after the single line matching $anchorRegex (capture 1 = its indentation).
 *
 * @param  list<string>  $lines
 * @return array{0: string, 1: string}|null  [new source, indentation of the anchor line]
 */
function insert_after_line(string $src, string $anchorRegex, array $lines, string $eol): ?array
{
    if (preg_match_all($anchorRegex, $src, $m, PREG_OFFSET_CAPTURE) !== 1) {
        return null; // missing, or ambiguous: both are reasons not to guess
    }

    $matchStart = $m[0][0][1];
    $lineEnd = strpos($src, "\n", $matchStart);
    $insertAt = $lineEnd === false ? strlen($src) : $lineEnd + 1;
    $prefix = $lineEnd === false ? $eol : '';

    return [
        substr($src, 0, $insertAt).$prefix.implode($eol, $lines).$eol.substr($src, $insertAt),
        $m[1][0][0] ?? '',
    ];
}

/** Add a `use` line after the last line matching $lastUseRegex. */
function add_use(string $src, string $useLine, string $lastUseRegex, string $eol): ?string
{
    if (str_contains($src, $useLine)) {
        return $src;
    }
    if (preg_match_all($lastUseRegex, $src, $m, PREG_OFFSET_CAPTURE) < 1) {
        return null;
    }
    $last = end($m[0]);
    $lineEnd = strpos($src, "\n", $last[1]);

    return $lineEnd === false ? null : substr($src, 0, $lineEnd + 1).$useLine.$eol.substr($src, $lineEnd + 1);
}

/**
 * Add a `use` line in alphabetical position among the lines matching $groupRegex (capture 1 = the class name).
 */
function add_use_sorted(string $src, string $useLine, string $shortName, string $groupRegex, string $eol): ?string
{
    if (str_contains($src, $useLine)) {
        return $src;
    }
    if (preg_match_all($groupRegex, $src, $m, PREG_OFFSET_CAPTURE) < 1) {
        return null;
    }
    foreach ($m[1] as $i => $cap) {
        if (strcmp($cap[0], $shortName) > 0) {
            $at = $m[0][$i][1];

            return substr($src, 0, $at).$useLine.$eol.substr($src, $at);
        }
    }

    return add_use($src, $useLine, $groupRegex, $eol);
}

/** Replace $old by $new when $old occurs exactly once ("\n" in both means the file's own line ending). */
function replace_once(string $src, string $old, string $new, string $eol): ?string
{
    $old = str_replace("\n", $eol, $old);
    $new = str_replace("\n", $eol, $new);

    return substr_count($src, $old) === 1 ? str_replace($old, $new, $src) : null;
}

function read_file(string $path, string $label): string
{
    if (! is_file($path)) {
        fail("$label not found at $path");
    }

    return (string) file_get_contents($path);
}

// ---------------------------------------------------------------------------------------------------------
// plan: compute every new source in memory first
// ---------------------------------------------------------------------------------------------------------
if (! is_file($root.'/artisan')) {
    fail("artisan not found in $root - extract the zip over the project root first (or pass --root=DIR).");
}
foreach (['app/Http/Middleware/GuardRealMoneyRoutes.php', 'app/Http/Controllers/Api/V1/PlayerTicketCenterController.php'] as $needed) {
    if (! is_file($root.'/'.$needed)) {
        fail("$needed is missing - extract the zip over the project root before running this script.");
    }
}

/** @var array<string, string> $new path => new content */
$new = [];
/** @var list<string> $report */
$report = [];

// ---- routes/api.php ------------------------------------------------------------------------------------
$apiPath = $root.'/routes/api.php';
$api = read_file($apiPath, 'routes/api.php');
$e = eol_of($api);

if (str_contains($api, "'api.v1.player.tickets'")) {
    $report[] = '[skip]    routes/api.php already has api.v1.player.tickets';
} else {
    $withUse = add_use(
        $api,
        'use App\\Http\\Controllers\\Api\\V1\\PlayerTicketCenterController;',
        '/^use App\\\\Http\\\\Controllers\\\\Api\\\\V1\\\\[A-Za-z0-9_]+;\r?$/m',
        $e,
    );
    $anchor = '/^([ \t]*)->name\(\'api\.v1\.player\.history\.cancel\'\);[ \t]*\r?$/m';
    $probe = $withUse === null ? null : insert_after_line($withUse, $anchor, ['x'], $e);
    if ($probe === null) {
        fail("routes/api.php: could not find the Api\\V1 imports and the single line ->name('api.v1.player.history.cancel'); to anchor on.");
    }
    $b = substr($probe[1], 0, max(0, strlen($probe[1]) - 4));
    $patched = insert_after_line($withUse, $anchor, [
        $b.'// My Tickets Center: read-only, owner-scoped. The body is the bare TicketCenterState that the Gold pages render.',
        $b."Route::get('/v1/player/tickets', [PlayerTicketCenterController::class, 'index'])",
        $b."    ->name('api.v1.player.tickets');",
        $b."Route::get('/v1/player/tickets/{ticket}', [PlayerTicketCenterController::class, 'show'])",
        $b."    ->where('ticket', '[A-Za-z0-9._-]+')",
        $b."    ->name('api.v1.player.tickets.show');",
    ], $e);
    $new[$apiPath] = $patched[0];
    $report[] = '[patch]   routes/api.php  + import + api.v1.player.tickets, api.v1.player.tickets.show';
}

// ---- routes/web.php ------------------------------------------------------------------------------------
$webPath = $root.'/routes/web.php';
$web = read_file($webPath, 'routes/web.php');
$e = eol_of($web);

if (str_contains($web, "'player.tickets.'") || str_contains($web, "'player.tickets.index'")) {
    $report[] = '[skip]    routes/web.php already has the player.tickets.* routes';
} else {
    $useLine = 'use App\\Http\\Controllers\\Player\\TicketCenterController;';
    $withUse = add_use($web, $useLine, '/^use App\\\\Http\\\\Controllers\\\\Player\\\\[A-Za-z0-9_]+;\r?$/m', $e)
        ?? add_use($web, $useLine, '/^use App\\\\Http\\\\Controllers\\\\Web\\\\PlayerWebController;\r?$/m', $e);
    $anchor = '/^([ \t]*)Route::get\(\'\/bets\', \[PlayerWebController::class, \'bets\'\]\)->name\(\'player\.bets\'\);[ \t]*\r?$/m';
    $probe = $withUse === null ? null : insert_after_line($withUse, $anchor, ['x'], $e);
    if ($probe === null) {
        fail("routes/web.php: could not find a Player controller import and the single line Route::get('/bets', [PlayerWebController::class, 'bets'])->name('player.bets'); to anchor on.");
    }
    $i = $probe[1];
    $patched = insert_after_line($withUse, $anchor, [
        '',
        $i.'// My Tickets Center (pages). The data comes from api.v1.player.tickets.',
        $i."Route::prefix('tickets')->name('player.tickets.')->group(function (): void {",
        $i."    Route::get('/', [TicketCenterController::class, 'index'])->name('index');",
        $i."    Route::get('/saved', [TicketCenterController::class, 'saved'])->name('saved');",
        $i."    Route::get('/shared', [TicketCenterController::class, 'shared'])->name('shared');",
        $i."    Route::get('/history', [TicketCenterController::class, 'history'])->name('history');",
        $i."    Route::get('/verification', [TicketCenterController::class, 'verification'])->name('verification');",
        $i."    Route::get('/{ticket}', [TicketCenterController::class, 'show'])",
        $i."        ->where('ticket', '[A-Za-z0-9._-]+')",
        $i."        ->name('show');",
        $i.'});',
    ], $e);
    $new[$webPath] = $patched[0];
    $report[] = '[patch]   routes/web.php  + import + player.tickets.{index,saved,shared,history,verification,show}';
}

// ---- vite.config.* ----------------------------------------------------------------------------------------
$viteInputs = [
    'resources/css/gold-shell.css',
    'resources/css/gold-tickets.css',
    'resources/js/gold-shell.js',
    'resources/js/gold-tickets.js',
];
$vitePath = null;
foreach (['vite.config.js', 'vite.config.mjs', 'vite.config.ts', 'vite.config.cjs'] as $name) {
    if (is_file($root.'/'.$name)) {
        $vitePath = $root.'/'.$name;
        break;
    }
}
$manual = null;
if ($vitePath === null) {
    $manual = 'no vite.config.* found in the project root';
} else {
    $vite = (string) file_get_contents($vitePath);
    $e = eol_of($vite);

    if (preg_match('/(input\s*:\s*\[)([^\]]*)(\])/s', $vite, $m, PREG_OFFSET_CAPTURE) !== 1) {
        $manual = basename($vitePath).' has no `input: [ ... ]` array I can extend safely';
    } else {
        preg_match_all('/[\'"]([^\'"]+)[\'"]/', $m[2][0], $q);
        $have = $q[1];
        $missing = array_values(array_diff($viteInputs, $have));
        $quote = str_contains($m[2][0], '"') && ! str_contains($m[2][0], "'") ? '"' : "'";

        if ($missing === []) {
            $report[] = '[skip]    '.basename($vitePath).' already lists the four gold inputs';
        } else {
            $body = $m[2][0];
            $trimmed = rtrim($body);
            $tail = substr($body, strlen($trimmed));
            if (str_contains($body, "\n")) {
                preg_match('/(?:^|\n)([ \t]*)[\'"][^\'"]+[\'"],?\s*$/', $trimmed, $im);
                $indent = $im[1] ?? '        ';
                $add = '';
                foreach ($missing as $path) {
                    $add .= $e.$indent.$quote.$path.$quote.',';
                }
                $newBody = $trimmed.(str_ends_with($trimmed, ',') ? '' : ',').$add.$tail;
            } else {
                $join = implode(', ', array_map(static fn (string $p): string => $quote.$p.$quote, $missing));
                $newBody = $trimmed.(str_ends_with($trimmed, ',') ? ' ' : ', ').$join.$tail;
            }
            $new[$vitePath] = substr($vite, 0, $m[2][1]).$newBody.substr($vite, $m[2][1] + strlen($body));
            $report[] = '[patch]   '.basename($vitePath).'  + '.implode(', ', array_map('basename', $missing));
        }

        if (! in_array('resources/js/prize-checker.js', $have, true)) {
            $report[] = '[warn]    resources/js/prize-checker.js is not a vite input in '.basename($vitePath)
                .'; the verification card needs it (your public results page normally registers it).';
        }
    }
}
if ($manual !== null) {
    $report[] = '[manual]  vite: '.$manual.'. Add these inputs to laravel({ input: [...] }):';
    foreach ($viteInputs as $p) {
        $report[] = '            '.$p;
    }
}

// ---- bootstrap/app.php: the licence gate in the web and api groups ---------------------------------------------
$bootPath = $root.'/bootstrap/app.php';
$boot = read_file($bootPath, 'bootstrap/app.php');
$e = eol_of($boot);

if (str_contains($boot, 'GuardRealMoneyRoutes::class')) {
    $report[] = '[skip]    bootstrap/app.php already mounts GuardRealMoneyRoutes';
} else {
    $withUse = add_use_sorted(
        $boot,
        'use App\\Http\\Middleware\\GuardRealMoneyRoutes;',
        'GuardRealMoneyRoutes',
        '/^use App\\\\Http\\\\Middleware\\\\([A-Za-z0-9_]+);\r?$/m',
        $e,
    );
    $anchor = '/^([ \t]*)\$middleware->appendToGroup\(\'api\', SetLocale::class\);[ \t]*\r?$/m';
    $patched = $withUse === null ? null : insert_after_line($withUse, $anchor, ['x'], $e);
    if ($patched === null) {
        fail("bootstrap/app.php: could not find the App\\Http\\Middleware imports and the single line \$middleware->appendToGroup('api', SetLocale::class); to anchor on.");
    }
    $i = $patched[1];
    $patched = insert_after_line($withUse, $anchor, [
        '',
        $i.'// Real-money licence gate: acts only on the routes named in config(\'real_money.guarded_routes\').',
        $i.'// Group middleware runs after routing, so it can read the matched route\'s name.',
        $i."\$middleware->appendToGroup('web', GuardRealMoneyRoutes::class);",
        $i."\$middleware->appendToGroup('api', GuardRealMoneyRoutes::class);",
    ], $e);
    $new[$bootPath] = $patched[0];
    $report[] = '[patch]   bootstrap/app.php  + import + GuardRealMoneyRoutes in the web and api groups';
}

// ---- config/real_money.php ---------------------------------------------------------------------------------
$rmPath = $root.'/config/real_money.php';
$rm = read_file($rmPath, 'config/real_money.php');
$e = eol_of($rm);

if (str_contains($rm, "'api.v1.deposits.store'")) {
    $report[] = '[skip]    config/real_money.php already lists the real money routes';
} else {
    $guarded = [
        '// Money in: every way a deposit is started, evidenced or confirmed by the player.',
        'player.deposit.store', 'player.deposit.proof', 'api.v1.deposits.store', 'api.v1.deposits.proof', 'api.v1.wallet.deposit',
        'api.v1.payments.intents.create', 'api.v1.deposit.promptpay.generate', 'api.v1.deposit.bank-transfer.intent',
        'api.v1.deposit.crypto.address', 'api.v1.deposit.slip.verify', 'api.v1.deposit.verify-slip', 'api.v1.deposit.truemoney.redeem',
        '// Money out: every way a withdrawal (or a commission payout, which is a withdrawal) is requested.',
        'player.withdraw.store', 'api.v1.withdrawals.store', 'api.v1.withdrawal.request', 'api.v1.wallet.withdraw',
        'api.v1.me.referral-center.payout-requests.store',
        '// Stakes: every way a bet or a ticket is placed, amended, repeated or confirmed.',
        'player.bets.purchase', 'player.bets.purchase.alias', 'api.v1.bets.purchase', 'api.v1.bets.purchase-bulk',
        'api.v1.bets.permutations.purchase', 'api.v1.bets.amend', 'api.v1.games.bets.store', 'api.v1.lotto.bets.place',
        'api.v1.me.bet-slip.confirm', 'api.v1.player.history.rebet', 'api.v1.glo-l6.purchases.store',
        'api.v1.glo-l6.reservations.store', 'api.v1.glo-l6.reservations.confirm',
    ];
    $lines = [];
    foreach ($guarded as $g) {
        $lines[] = str_starts_with($g, '//') ? '        '.$g : "        '".$g."',";
    }
    $listText = "'guarded_routes' => [\n".implode("\n", $lines)."\n    ],";

    if (preg_match('/\'guarded_routes\' => \[(.*?)\R    \],/s', $rm, $m, PREG_OFFSET_CAPTURE) !== 1
        || ! str_contains($m[1][0], "'player.deposit.store'")
        || ! str_contains($m[1][0], "'api.bulk-bet.store'")) {
        fail("config/real_money.php: the guarded_routes block is not the one this script was written against. Edit it by hand: see tools/snippets/real_money.guarded_routes.txt");
    }
    $out = substr($rm, 0, $m[0][1]).str_replace("\n", $e, $listText).substr($rm, $m[0][1] + strlen($m[0][0]));

    $comment = replace_once(
        $out,
        "    | Routes protected by the licence gate.\n",
        "    | Routes protected by the licence gate (route NAMES).\n"
        ."    |\n"
        ."    | App\\Http\\Middleware\\GuardRealMoneyRoutes (appended to the `web` and `api`\n"
        ."    | middleware groups in bootstrap/app.php) refuses these routes with 403\n"
        ."    | REAL_MONEY_NOT_LICENSED while REAL_MONEY_ENABLED is true and the licence is\n"
        ."    | incomplete, expired, unsigned, or does not cover payment.country. While the\n"
        ."    | switch is closed it does nothing: RealMoneyGate already refuses.\n"
        ."    |\n"
        ."    | A name that matches no route guards nothing, and a new money route that is\n"
        ."    | not listed here is unguarded: tests/Feature/RealMoney/RealMoneyGuardedRoutesTest\n"
        ."    | fails on both. Inbound provider webhooks are deliberately absent (money that\n"
        ."    | already moved must still be recorded), and so are cancellations and refunds\n"
        ."    | (blocking them would trap a player's money).\n",
        $e,
    );
    $header = $comment === null ? null : replace_once(
        $comment,
        "| If ANY field is missing, empty, or expired, real-money routes return\n| 403 REAL_MONEY_NOT_LICENSED and no money can move.\n",
        "| If ANY field is missing, empty, or expired, or the licence does not cover\n"
        ."| the deployment's market (payment.country), the routes named in\n"
        ."| `guarded_routes` below return 403 REAL_MONEY_NOT_LICENSED and no money can\n"
        ."| move through them. The gate only acts while REAL_MONEY_ENABLED is true; a\n"
        ."| closed switch is already refused by RealMoneyGate with its own codes.\n",
        $e,
    );
    if ($comment === null || $header === null) {
        fail('config/real_money.php: the comment lines around guarded_routes / the licence header differ from the ones this script was written against. Edit by hand: see tools/snippets/real_money.guarded_routes.txt');
    }
    $new[$rmPath] = $header;
    $report[] = '[patch]   config/real_money.php  guarded_routes: 8 names (4 dead) -> 30 real money routes; header corrected';
}

// ---- config/operations_readiness.php -----------------------------------------------------------------------
$orPath = $root.'/config/operations_readiness.php';
$or = read_file($orPath, 'config/operations_readiness.php');
$e = eol_of($or);
$changed = false;

if (str_contains($or, "'payment.gateways.promptpay.bank_webhooks.kbank.webhook_secret'")) {
    $report[] = '[skip]    config/operations_readiness.php payment.promptpay lane already corrected';
} else {
    $oldLane = "        'payment.promptpay' => [\n"
        ."            'switch' => 'payment.gateways.promptpay.enabled',\n"
        ."            'credentials' => [\n"
        ."                'payment.gateways.promptpay.target',\n"
        ."                'payment.gateways.promptpay.webhook_secret',\n"
        ."            ],\n"
        ."            'declared' => [\n"
        ."                'payment.gateways.promptpay.enabled',\n"
        ."                'payment.gateways.promptpay.target',\n"
        ."            ],\n"
        ."            'note' => 'PromptPay QR. The inbound driver is not built, so enabling the switch changes nothing until it is.',\n"
        ."        ],\n";
    $newLane = "        'payment.promptpay' => [\n"
        ."            'switch' => 'payment.gateways.promptpay.enabled',\n"
        ."            'credentials' => [\n"
        ."                'payment.gateways.promptpay.merchant_id',\n"
        ."            ],\n"
        ."            'declared' => [\n"
        ."                'payment.gateways.promptpay.enabled',\n"
        ."                'payment.gateways.promptpay.merchant_id',\n"
        ."                'payment.gateways.promptpay.bank_webhooks.kbank.webhook_secret',\n"
        ."                'payment.gateways.promptpay.bank_webhooks.scb.webhook_secret',\n"
        ."            ],\n"
        ."            'note' => 'PromptPay QR. A deposit is credited automatically only when SCB or KBank sends a signed bank notification to /api/v1/payments/bank-webhook/{scb|kbank} and PromptPayDepositMatcher matches its reference and amount. Provision at least one bank webhook secret (KBANK_WEBHOOK_SECRET or SCB_WEBHOOK_SECRET) and register that callback URL with the bank; this lane only tracks the merchant id.',\n"
        ."        ],\n";
    $out = replace_once($or, $oldLane, $newLane, $e);
    if ($out === null) {
        fail('config/operations_readiness.php: the payment.promptpay lane is not the one this script was written against. Edit it by hand: see tools/snippets/operations_readiness.txt');
    }
    $or = $out;
    $changed = true;
    $report[] = '[patch]   config/operations_readiness.php  payment.promptpay lane: real keys, real note';
}

if (! str_contains($or, "'otp.account'")) {
    $report[] = '[skip]    config/operations_readiness.php has no otp.account lane';
} else {
    $oldOtp = "        'otp.account' => [\n"
        ."            'switch' => null,\n"
        ."            'credentials' => [],\n"
        ."            'declared' => [\n"
        ."                'account.otp',\n"
        ."            ],\n"
        ."            'note' => 'Account OTP. No configuration section exists for it yet.',\n"
        ."        ],\n";
    $newOtp = "        // The otp.account lane was removed: no SMS / e-mail OTP feature and no account.otp configuration exist, so it could only\n"
        ."        // ever report \"not declared\". The second factor that is built is TOTP, checked by security:readiness-check.\n"
        ."        // Add the lane back together with the feature.\n";
    $out = replace_once($or, $oldOtp, $newOtp, $e);
    if ($out === null) {
        fail('config/operations_readiness.php: the otp.account lane is not the one this script was written against. Remove it by hand: see tools/snippets/operations_readiness.txt');
    }
    $or = $out;
    $changed = true;
    $report[] = '[patch]   config/operations_readiness.php  otp.account lane removed (no such feature)';
}
if ($changed) {
    $new[$orPath] = $or;
}

// ---- resources/views/player/dashboard-gold.blade.php: two route names that do not exist --------------------------
// Edited in place and never shipped in the zip, so nothing you changed in that view is overwritten.
$dashPath = $root.'/resources/views/player/dashboard-gold.blade.php';
if (! is_file($dashPath)) {
    $report[] = '[skip]    resources/views/player/dashboard-gold.blade.php not found';
} else {
    $dash = (string) file_get_contents($dashPath);
    $dashChanged = [];
    foreach ([
        ["\$r('wallet.conversion.index')", "\$r('player.wallet.conversion')"],
        ["\$r('support.portal')", "\$r('support.index')"],
    ] as [$deadName, $realName]) {
        if (str_contains($dash, $deadName)) {
            $dash = str_replace($deadName, $realName, $dash);
            $dashChanged[] = $deadName.' -> '.$realName;
        }
    }
    if ($dashChanged === []) {
        $report[] = '[skip]    dashboard-gold.blade.php has no dead route names';
    } else {
        $new[$dashPath] = $dash;
        $report[] = '[patch]   dashboard-gold.blade.php  '.implode(' ; ', $dashChanged);
    }
}

// ---------------------------------------------------------------------------------------------------------
// apply
// ---------------------------------------------------------------------------------------------------------
foreach ($report as $line) {
    say($line);
}

if ($new === []) {
    say('Nothing to change.');
    exit(0);
}
if ($dryRun) {
    say('Dry run: nothing written.');
    exit(0);
}

$written = [];
foreach ($new as $path => $content) {
    $backup = $path.'.bak-apply';
    if (! is_file($backup) && ! copy($path, $backup)) {
        fail("could not create the backup $backup");
    }
    if (file_put_contents($path, $content) === false) {
        fail("could not write $path");
    }
    $written[] = $path;
}

$restore = static function () use ($written): void {
    foreach ($written as $path) {
        $backup = $path.'.bak-apply';
        if (is_file($backup)) {
            copy($backup, $path);
        }
    }
};

foreach ($written as $path) {
    if (! str_ends_with($path, '.php') || str_ends_with($path, '.blade.php')) {
        continue;
    }
    $out = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($path).' 2>&1', $out, $code);
    if ($code !== 0) {
        $restore();
        fail("php -l failed on $path, every file was restored from its .bak-apply backup:\n".implode("\n", $out));
    }
}

say('Done. Backups: <file>.bak-apply');
say('Next: php artisan route:list --name=tickets ; php artisan config:clear ; php artisan optimize:clear ; npm run build');
say('      php artisan test tests/Unit/Player/TicketCenter tests/Unit/Http/Middleware tests/Feature/RealMoney');
