<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Exchange rates shown on the Convert & Transfer Center
|--------------------------------------------------------------------------
| Real rates by default: Frankfurter (https://frankfurter.dev) — a free, key-less
| reference-rate API. Reference rates are published once or a few times a working
| day, so the pages label them "Reference Rate" and they are for information only;
| wallet conversions and transfers never apply them (both wallets hold one currency),
| and `finance.currency.conversion_enabled` is untouched.
|
| Nothing is ever invented: if the call fails or the payload is invalid, the pages
| say the rate is unavailable. EXCHANGE_RATE_DRIVER=none switches the feature off.
|
| Base currency: EXCHANGE_RATE_BASE, or — left empty — the site currency
| (payment.currency.default), so a BDT or USD deployment shows its own base.
|
| Your own provider: set EXCHANGE_RATE_URL (a full URL). The response may be either
| a flat list of {"date","base","quote","rate"} rows or an object holding the rates at
| `rates_path`; the payload's base must equal the base above or it is refused.
*/
$quotes = array_values(array_filter(array_map(
    static fn (string $q): string => strtoupper(trim($q)),
    explode(',', (string) env('EXCHANGE_RATE_QUOTES', 'USD,BDT,THB,EUR,GBP,JPY,CNY,SGD,MYR')),
)));

// EXCHANGE_RATE_FIXED="USD=0.0275,BDT=3.90"  (driver = config only)
$fixed = [];
foreach (explode(',', (string) env('EXCHANGE_RATE_FIXED', '')) as $pair) {
    if (str_contains($pair, '=')) {
        [$code, $rate] = array_map('trim', explode('=', $pair, 2));
        if ($code !== '' && $rate !== '') {
            $fixed[strtoupper($code)] = $rate;
        }
    }
}

return [
    // http (default: Frankfurter reference rates) | fx (your own FxRateProvider rows, no outbound call) | config (fixed, operator-set) | none
    'driver' => env('EXCHANGE_RATE_DRIVER', 'http'),

    // empty = the site currency
    'base' => strtoupper(trim((string) env('EXCHANGE_RATE_BASE', ''))),

    // Quote currencies to show, in this order (the base is dropped automatically).
    'quotes' => $quotes,
    // The pair on the hub card and the header chip; empty = the first available quote.
    'primary_quote' => strtoupper(trim((string) env('EXCHANGE_RATE_PRIMARY', ''))),

    // driver = config: fixed rates, e.g. for a demo
    'config' => $fixed,

    // driver = http
    'http' => [
        // empty = Frankfurter v2 for the base and quotes above
        'url' => env('EXCHANGE_RATE_URL'),
        'token' => env('EXCHANGE_RATE_TOKEN'),
        'timeout' => (int) env('EXCHANGE_RATE_TIMEOUT', 3),
        // Rates change at most a few times a working day; a persistent cache store (file/redis/database) is expected.
        'cache_seconds' => (int) env('EXCHANGE_RATE_CACHE_SECONDS', 900),
        // If the feed is down, keep showing the LAST REAL rate received (with its own date, flagged `stale`) for this many minutes
        // instead of nothing. Same default as the project's FX display age (player_experience.wallet.fx_max_age_minutes = 1 day).
        // 0 = never show an older rate; the pages then say the rate is unavailable.
        'stale_minutes' => (int) env('EXCHANGE_RATE_STALE_MINUTES', 1440),
        // Only for the object shape: dot-paths into your JSON.
        'rates_path' => 'rates',
        'base_path' => 'base',
        'updated_at_path' => 'date',
        // true only if your own provider is genuinely real-time; the pages then say "Live Rate" instead of "Reference Rate".
        'live' => (bool) env('EXCHANGE_RATE_LIVE', false),
    ],
];
