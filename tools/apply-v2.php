<?php

declare(strict_types=1);

/**
 * v2 patcher: wires the Referral page, the ticket download and the dashboard endpoint into the project.
 *   php tools/apply-v2.php [--dry-run] [--root=DIR]
 * Idempotent. Every anchor is located BEFORE anything is written (a mismatch changes nothing and names the file),
 * line endings are kept, each changed file is copied to <file>.bak-apply2, PHP files are linted afterwards and
 * every backup is restored if a lint fails.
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

/** [offsetOfOpeningBrace, offsetOfClosingBrace] of a method body, found with the PHP tokenizer (strings and comments cannot confuse it). */
$methodBody = static function (string $src, string $name): array {
    $tokens = token_get_all($src);
    $off = 0;
    $found = false;
    $depth = 0;
    $start = 0;
    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        $t = $tokens[$i];
        $text = is_array($t) ? $t[1] : $t;
        if (! $found && is_array($t) && $t[0] === T_FUNCTION) {
            $j = $i + 1;
            while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING && $tokens[$j][1] === $name) {
                $found = true;
            }
        }
        if ($found) {
            if ($text === '{' || $text === '${') {
                if ($depth === 0) {
                    $start = $off;
                }
                $depth++;
            } elseif ($text === '}') {
                $depth--;
                if ($depth === 0) {
                    return [$start, $off];
                }
            }
        }
        $off += strlen($text);
    }
    throw new RuntimeException("method $name() not found");
};

// 1. routes/api.php: api.v1.player.dashboard, placed next to its .summary / .wagers siblings -----------------------
$f = 'routes/api.php';
$s = $read($f);
if ($s === null) {
    $errors[] = "$f is missing";
} elseif (str_contains($s, "->name('api.v1.player.dashboard')")) {
    $notes[] = "$f: api.v1.player.dashboard already present";
} elseif (preg_match('/^([ \t]*)Route::get\(\'\/v1\/player\/dashboard\/summary\'[^\n]*\n/m', $s, $m, PREG_OFFSET_CAPTURE)) {
    $line = $m[1][0]."Route::get('/v1/player/dashboard', \\App\\Http\\Controllers\\Api\\V1\\PlayerDashboardStateController::class)->name('api.v1.player.dashboard');".$eol($s);
    $writes[$f] = substr($s, 0, $m[0][1]).$line.substr($s, $m[0][1]);
    $notes[] = "$f: adds GET /v1/player/dashboard (api.v1.player.dashboard)";
} else {
    $errors[] = "$f: anchor not found (the /v1/player/dashboard/summary route)";
}

// 2. routes/web.php: player.referral and player.tickets.download, inside the dashboard's own authenticated group -----
$f = 'routes/web.php';
$s = $read($f);
if ($s === null) {
    $errors[] = "$f is missing";
} else {
    $add = '';
    if (! str_contains($s, "->name('player.referral')")) {
        $add .= "Route::get('/referral', \\App\\Http\\Controllers\\Player\\ReferralPageController::class)->name('player.referral');";
    }
    if (! str_contains($s, "->name('player.tickets.download')")) {
        $add .= ($add === '' ? '' : '@@')."Route::get('/tickets/{ticket}/download', \\App\\Http\\Controllers\\Player\\TicketDownloadController::class)->where('ticket', '[A-Za-z0-9._-]+')->name('player.tickets.download');";
    }
    if ($add === '') {
        $notes[] = "$f: referral and download routes already present";
    } elseif (preg_match('/^([ \t]*)Route::get\(\'\/dashboard\', \[PlayerWebController::class, \'dashboard\'\]\)->name\(\'player\.dashboard\'\);[^\n]*\n/m', $s, $m, PREG_OFFSET_CAPTURE)) {
        $nl = $eol($s);
        $lines = '';
        foreach (explode('@@', $add) as $one) {
            $lines .= $m[1][0].$one.$nl;
        }
        $at = $m[0][1] + strlen($m[0][0]);
        $writes[$f] = substr($s, 0, $at).$lines.substr($s, $at);
        $notes[] = "$f: adds ".implode(' + ', array_map(static fn ($x) => str_contains($x, 'referral') ? 'player.referral' : 'player.tickets.download', explode('@@', $add)));
    } else {
        $errors[] = "$f: anchor not found (the player.dashboard route)";
    }
}

// 3. PlayerWebController::dashboard() delegates to the shared service ---------------------------------------------
$f = 'app/Http/Controllers/Web/PlayerWebController.php';
$s = $read($f);
if ($s === null) {
    $errors[] = "$f is missing";
} elseif (str_contains($s, 'PlayerDashboardStateService')) {
    $notes[] = "$f: already delegates to PlayerDashboardStateService";
} else {
    try {
        [$a, $b] = $methodBody($s, 'dashboard');
        $nl = $eol($s);
        $body = implode($nl, [
            '{',
            '        $built = app(PlayerDashboardStateService::class)->build(Auth::user());',
            '',
            "        return view('player.dashboard-gold', [",
            "            'state' => \$built['state'],",
            "            // The countdown target is the OPEN draw's betting close, rendered by the server",
            '            // as a full ISO 8601 instant; null when no draw is open (no fabricated fallback).',
            "            'bettingClosesAt' => \$built['bettingClosesAt'],",
            '        ]);',
            '    }',
        ]);
        $new = substr($s, 0, $a).$body.substr($s, $b + 1);
        if (! preg_match_all('/^use [^;]+;\r?$/m', $new, $uses, PREG_OFFSET_CAPTURE)) {
            throw new RuntimeException('no use block');
        }
        $last = end($uses[0]);
        $at = $last[1] + strlen(rtrim($last[0], "\r"));
        $new = substr($new, 0, $at).$nl.'use App\\Services\\Player\\Dashboard\\PlayerDashboardStateService;'.substr($new, $at);
        $writes[$f] = $new;
        $notes[] = "$f: dashboard() now builds its state through PlayerDashboardStateService (same numbers as the endpoint)";
    } catch (Throwable $e) {
        $errors[] = "$f: ".$e->getMessage();
    }
}

// 3b. bKash callback authentication: the public return route + the signed callbackURL in BkashGateway --------------
$f = 'routes/web.php';
$s = $writes[$f] ?? $read($f);
if ($s !== null && ! str_contains($s, "->name('payments.bkash.callback')")) {
    if (preg_match('/^([ \t]*)Route::get\(\$callbackPath\(\'success_url\'[^\n]*\n/m', $s, $m, PREG_OFFSET_CAPTURE)) {
        $line = $m[1][0]."Route::get('/payments/bkash/callback/{state}', \\App\\Http\\Controllers\\Payment\\BkashCallbackController::class)->where('state', '[A-Za-z0-9_.-]+')->withoutMiddleware(['auth', 'auth.session'])->middleware('throttle:60,1')->name('payments.bkash.callback');".$eol($s);
        $writes[$f] = substr($s, 0, $m[0][1]).$line.substr($s, $m[0][1]);
        $notes[] = "$f: adds GET /payments/bkash/callback/{state} (payments.bkash.callback)";
    } else {
        $errors[] = "$f: anchor not found (the payment success_url return route)";
    }
}
$f = 'app/Services/Payment/Drivers/BkashGateway.php';
$s = $read($f);
if ($s === null) {
    $errors[] = "$f is missing";
} elseif (str_contains($s, 'ProviderCallbackState::issue')) {
    $notes[] = "$f: callbackURL already signed";
} else {
    $old = "'callbackURL' => \$this->successUrl().'?reference='.\$deposit->reference_number,";
    $new = "'callbackURL' => route('payments.bkash.callback', ['state' => ProviderCallbackState::issue('bkash', (string) \$deposit->reference_number, (int) \$deposit->getKey(), (int) \$deposit->user_id)]),";
    if (substr_count($s, $old) !== 1) {
        $errors[] = "$f: the callbackURL line was not found exactly once";
    } elseif (! preg_match('/^use [^;]+;\r?$/m', $s, $um, PREG_OFFSET_CAPTURE)) {
        $errors[] = "$f: no use block";
    } else {
        $s = str_replace($old, $new, $s);
        $at = $um[0][1] + strlen(rtrim($um[0][0], "\r"));
        $writes[$f] = substr($s, 0, $at).$eol($s).'use App\\Services\\Payment\\ProviderCallbackState;'.substr($s, $at);
        $notes[] = "$f: the bKash callbackURL now carries a signed state (ProviderCallbackState)";
    }
}

// 3c. Nagad API mode: gateway checkout, the original-checkout proof, config keys and the public callback route -----------
$f = 'app/Services/Payment/Drivers/NagadGateway.php';
$s = $read($f);
if ($s === null) {
    $errors[] = "$f is missing";
} elseif (str_contains($s, 'NagadCheckout::class')) {
    $notes[] = "$f: already creates the Nagad checkout through NagadCheckout";
} else {
    try {
        [$a, $b] = $methodBody($s, 'initiateDeposit');
        $region = substr($s, $a, $b - $a + 1);
        $anchor = '        $merchantId = $this->merchantId();';
        $pos = strpos($region, $anchor);
        if ($pos === false || substr_count($region, $anchor) !== 1) {
            throw new RuntimeException('the $merchantId anchor is not inside initiateDeposit() exactly once');
        }
        $nl = $eol($s);
        $newRegion = substr($region, 0, $pos).'        return app(\\App\\Services\\Payment\\Nagad\\NagadCheckout::class)->initiate($deposit);'.$nl.'    }';
        $writes[$f] = substr($s, 0, $a).$newRegion.substr($s, $b + 1);
        $notes[] = "$f: API mode now creates the real Nagad checkout (initialize + complete); manual mode is untouched";
    } catch (Throwable $e) {
        $errors[] = "$f: ".$e->getMessage();
    }
}
$f = 'app/Services/Payment/DepositCheckoutService.php';
$s = $read($f);
if ($s === null) {
    $errors[] = "$f is missing";
} elseif (str_contains($s, 'function lockedNagadSettlement')) {
    $notes[] = "$f: lockedNagadSettlement already present";
} elseif (preg_match('/^([ \t]*)\/\*\* Read-only fingerprint[^\n]*\n[ \t]*public function stripeConfigurationFingerprint/m', $s, $m, PREG_OFFSET_CAPTURE)) {
    $nl = $eol($s);
    $method = implode($nl, [
        '    public function lockedNagadSettlement(Deposit $route): array',
        '    {',
        '        if (DB::transactionLevel() < 1) {',
        "            \$this->refuse('nagad_settlement_transaction_required', 'Original settlement validation requires its SQL root.');",
        '        }',
        '        [$row, $wallet, $payment, $attempt] = $this->locked($route);',
        "        if (! \$attempt || \$attempt->provider !== 'nagad' || \$attempt->state !== 'projected') {",
        "            \$this->refuse('nagad_settlement_original_unproven', 'Recover the owned original Nagad checkout before settlement.');",
        '        }',
        "        \$this->assertOriginal(\$row, \$payment, \$attempt, 'nagad');",
        "        \$reference = \$this->custody(\$attempt)['response']['provider_reference'];",
        '        if ($row->provider_reference !== $reference || $payment->gateway_reference !== $reference',
        '            || $row->method !== PaymentMethod::Nagad || $row->currency !== Currency::BDT) {',
        "            \$this->refuse('nagad_settlement_original_unproven', 'The projected original Nagad checkout differs.');",
        '        }',
        '',
        '        return [$row, $wallet, $payment, $attempt, $reference];',
        '    }',
        '',
        '',
    ]);
    $writes[$f] = substr($s, 0, $m[0][1]).$method.substr($s, $m[0][1]);
    $notes[] = "$f: adds lockedNagadSettlement (the Nagad twin of lockedBkashSettlement)";
} else {
    $errors[] = "$f: anchor not found (stripeConfigurationFingerprint)";
}
$f = 'config/payment.php';
$s = $read($f);
if ($s === null) {
    $errors[] = "$f is missing";
} elseif (str_contains($s, 'NAGAD_PRIVATE_KEY')) {
    $notes[] = "$f: Nagad key settings already present";
} elseif (preg_match('/^([ \t]*)\'enabled\' => StrictBoolean::orClosed\(env\(\'NAGAD_ENABLED\'\)\),[^\n]*\n/m', $s, $m, PREG_OFFSET_CAPTURE)) {
    $nl = $eol($s);
    $ind = $m[1][0];
    $ins = $ind."'public_key' => env('NAGAD_PUBLIC_KEY'),".$nl.$ind."'private_key' => env('NAGAD_PRIVATE_KEY'),".$nl;
    $at = $m[0][1] + strlen($m[0][0]);
    $writes[$f] = substr($s, 0, $at).$ins.substr($s, $at);
    $notes[] = "$f: adds NAGAD_PUBLIC_KEY (Nagad PG public key) and NAGAD_PRIVATE_KEY (merchant RSA private key)";
} else {
    $errors[] = "$f: anchor not found (the nagad enabled line)";
}
$f = 'routes/web.php';
$s = $writes[$f] ?? $read($f);
if ($s !== null && ! str_contains($s, "->name('payments.nagad.callback')")) {
    if (preg_match('/^([ \t]*)Route::get\(\'\/payments\/bkash\/callback\/\{state\}\'[^\n]*\n/m', $s, $m, PREG_OFFSET_CAPTURE)) {
        $line = $m[1][0]."Route::get('/payments/nagad/callback/{state}', \\App\\Http\\Controllers\\Payment\\NagadCallbackController::class)->where('state', '[A-Za-z0-9_.-]+')->withoutMiddleware(['auth', 'auth.session'])->middleware('throttle:60,1')->name('payments.nagad.callback');".$eol($s);
        $at = $m[0][1] + strlen($m[0][0]);
        $writes[$f] = substr($s, 0, $at).$line.substr($s, $at);
        $notes[] = "$f: adds GET /payments/nagad/callback/{state} (payments.nagad.callback)";
    } else {
        $errors[] = "$f: anchor not found (the bKash callback route; apply the bKash step first)";
    }
}

// 3d. Bank-slip auto-credit: (i) accept the placeholder provider_reference the gateway assigns, (ii) capture the Payment first ---
$f = 'app/Services/Payment/BankSlipVerificationService.php';
$s = $read($f);
if ($s === null) {
    $errors[] = "$f is missing";
} else {
    $nl = $eol($s);
    $changed = [];
    if (! str_contains($s, 'function referenceMatches')) {
        $cond = '($deposit->provider_reference !== null && $deposit->provider_reference !== $result->transRef)';
        $opt = "'provider_reference' => \$result->transRef,";
        $anchor = '    private static function normaliseBank(string $bank): string';
        if (substr_count($s, $cond) !== 2 || substr_count($s, $opt) !== 1 || substr_count($s, $anchor) !== 1) {
            $errors[] = "$f: reference anchors not found (provider_reference checks x2, complete() option x1, normaliseBank x1)";
        } else {
            $s = str_replace($cond, '! self::referenceMatches($deposit, $result->transRef)', $s);
            $s = str_replace($opt, "'provider_reference' => \$deposit->provider_reference ?? \$result->transRef,", $s);
            $s = str_replace($anchor, implode($nl, [
                '    /**',
                '     * A deposit created through the API already carries the placeholder reference the bank-transfer gateway assigned at',
                "     * initiation (BANK-SLIP-<deposit reference>), which is also the Payment's gateway_reference. A verified slip may settle a",
                '     * deposit that has no reference yet, the slip\'s own transaction reference, or that placeholder; anything else is another',
                '     * deposit\'s evidence. The slip\'s transRef stays unique in deposit_slip_verifications and its hash is kept in the metadata.',
                '     */',
                '    private static function referenceMatches(Deposit $deposit, string $transRef): bool',
                '    {',
                '        $reference = $deposit->provider_reference;',
                '',
                "        return \$reference === null || \$reference === \$transRef || \$reference === 'BANK-SLIP-'.\$deposit->reference_number;",
                '    }',
                '',
                '',
            ]).$anchor, $s);
            $changed[] = 'accepts the gateway\'s placeholder reference';
        }
    }
    if (! str_contains($s, 'function capturePayment')) {
        $call = '                $this->completionService()->complete($deposit, options: [';
        $anchor = '    private static function normaliseBank(string $bank): string';
        if (substr_count($s, $call) !== 1 || substr_count($s, $anchor) !== 1) {
            $errors[] = "$f: capture anchors not found (complete() call x1, normaliseBank x1)";
        } else {
            $s = str_replace($call, '                $this->capturePayment($deposit, $result->transRef);'.$nl.$call, $s);
            $s = str_replace($anchor, implode($nl, [
                '    /**',
                '     * The Payment created at initiation must be Captured before the deposit is completed (DepositIntegrityGuard::payment() refuses',
                '     * anything else), exactly as ManualWalletDepositSettlementService does for the manual rails. Runs inside the credit transaction.',
                '     */',
                '    private function capturePayment(Deposit $deposit, string $transRef): void',
                '    {',
                '        $payments = \\App\\Models\\Payment::query()->where(\'payable_type\', Deposit::class)->where(\'payable_id\', $deposit->getKey())->lockForUpdate()->get();',
                '        $payment = $payments->count() === 1 ? $payments->first() : null;',
                '        if (! $payment instanceof \\App\\Models\\Payment',
                '            || ! in_array($payment->status, [\\App\\Enums\\PaymentStatus::Pending, \\App\\Enums\\PaymentStatus::Authorized], true)',
                '            || $deposit->provider_reference === null',
                '            || $payment->gateway_reference !== $deposit->provider_reference',
                '            || $payment->method !== $deposit->method',
                '            || (int) $payment->user_id !== (int) $deposit->user_id) {',
                "            throw FinancialException::withCode('slip_deposit_no_longer_creditable', 'The checkout record of the matched deposit cannot be proven.');",
                '        }',
                '',
                '        $payment->status = \\App\\Enums\\PaymentStatus::Captured;',
                '        $payment->captured_at = now();',
                '        $metadata = is_array($payment->metadata) ? $payment->metadata : [];',
                "        \$metadata['bank_slip_verification'] = ['trans_ref_hash' => hash('sha256', \$transRef), 'at' => now()->toIso8601String()];",
                '        $payment->metadata = $metadata;',
                '        $payment->save();',
                '    }',
                '',
                '',
            ]).$anchor, $s);
            $changed[] = 'captures the Payment before completing the deposit';
        }
    }
    if ($changed !== []) {
        $writes[$f] = $s;
        $notes[] = "$f: ".implode('; ', $changed);
    } elseif (! isset($errors[count($errors) - 1]) || ! str_contains((string) end($errors), $f)) {
        $notes[] = "$f: slip settlement fixes already present";
    }
}

// 4. vite.config.*: the two referral assets ------------------------------------------------------------------------
$vite = null;
foreach (['vite.config.js', 'vite.config.mjs', 'vite.config.ts'] as $cand) {
    if (is_file("$root/$cand")) {
        $vite = $cand;
        break;
    }
}
if ($vite === null) {
    $errors[] = 'vite.config.* not found: add resources/css/gold-referral.css and resources/js/gold-referral.js to the laravel() input list by hand';
} else {
    $s = (string) $read($vite);
    if (str_contains($s, 'gold-referral')) {
        $notes[] = "$vite: referral assets already listed";
    } elseif (preg_match('/([\'"])resources\/js\/gold-tickets\.js\1/', $s, $m, PREG_OFFSET_CAPTURE)) {
        $q = $m[1][0];
        $at = $m[0][1] + strlen($m[0][0]);
        $writes[$vite] = substr($s, 0, $at).", {$q}resources/css/gold-referral.css{$q}, {$q}resources/js/gold-referral.js{$q}".substr($s, $at);
        $notes[] = "$vite: adds the two referral assets";
    } else {
        $errors[] = "$vite: gold-tickets.js is not in the input list; run tools/apply.sh (v1) first";
    }
}

if (! is_dir("$root/vendor/mpdf/qrcode")) {
    $notes[] = '[manual] run: composer require mpdf/qrcode   (the ticket PDF draws its QR with it; without it the PDF has no QR)';
}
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
    if (! is_file("$path.bak-apply2")) {
        copy($path, "$path.bak-apply2");
    }
    $backed[] = $rel;
    file_put_contents($path, $content);
}
$bad = [];
foreach ($writes as $rel => $_) {
    if (str_ends_with($rel, '.php')) {
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg("$root/$rel").' 2>&1', $out, $code);
        if ($code !== 0) {
            $bad[] = $rel;
        }
    }
}
if ($bad !== []) {
    foreach ($backed as $rel) {
        copy("$root/$rel.bak-apply2", "$root/$rel");
    }
    fwrite(STDERR, 'Lint failed for '.implode(', ', $bad).". Every file was restored from its .bak-apply2 copy.\n");
    exit(1);
}
echo 'Applied: '.implode(', ', array_keys($writes)).".\n";
