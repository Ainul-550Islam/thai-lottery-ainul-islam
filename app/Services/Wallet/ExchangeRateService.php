<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Enums\Currency;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Single place the UI reads exchange rates from. It never fabricates a rate:
 * no driver / a failed call / an invalid payload all mean "no rate".
 *
 * Base currency: exchange_rates.base, or — when empty — the site currency (payment.currency.default), so a
 * BDT or USD deployment is not forced onto THB. The platform's own currencies (THB, USD, BDT) lead the quote list.
 *
 * Default source: Frankfurter v2 (https://api.frankfurter.dev/v2/rates) — a free reference-rate API that
 * needs no key. A reference rate is published once or a few times a working day, so it is labelled
 * "Reference Rate", not "Live Rate" (set EXCHANGE_RATE_LIVE=true only for a feed that really is live).
 *
 * Driver `fx` reads the project's OWN display-rate store instead (App\Services\Fx\FxRateProvider: rows an operator typed
 * into the FxRateSnapshot resource or recorded with `php artisan fx:import`, switched on with PLAYER_FX_DRIVER=manual). It applies
 * the same maximum age as FxDisplayService (player_experience.wallet.fx_max_age_minutes) and never shows a missing or stale pair.
 * No outbound call is made in that mode.
 *
 * Two payload shapes are understood (driver `http`):
 *   - a flat list of rows  [{"date":"2026-11-19","base":"THB","quote":"USD","rate":0.0277}, …]   (Frankfurter v2)
 *   - an object of rates   {"base":"THB","date":"2026-11-19","rates":{"USD":0.0277}}            (Frankfurter v1, most others)
 * A payload whose base differs from exchange_rates.base is refused — bases are never mixed.
 */
final class ExchangeRateService
{
    /** A failed call is remembered this long so a slow/down API cannot stall every page (the last real rate, if kept, is shown meanwhile). */
    private const FAILURE_SECONDS = 30;

    /** @return array{base:string,rates:array<string,string>,updated_at:?string,source:string,label:string,stale?:bool}|null */
    public function snapshot(): ?array
    {
        return match ((string) config('exchange_rates.driver', 'none')) {
            'config' => $this->fromConfig(),
            'http' => $this->fromHttp(),
            'fx' => $this->fromFx(),
            default => null,
        };
    }

    /** @return array{base:string,quote:string,rate:string,updated_at:?string,source:string,label:string}|null */
    public function primary(): ?array
    {
        $snapshot = $this->snapshot();
        if ($snapshot === null || $snapshot['rates'] === []) {
            return null;
        }

        $wanted = strtoupper((string) config('exchange_rates.primary_quote', ''));
        $quote = array_key_exists($wanted, $snapshot['rates']) ? $wanted : (string) array_key_first($snapshot['rates']);

        return [
            'base' => $snapshot['base'],
            'quote' => $quote,
            'rate' => $snapshot['rates'][$quote],
            'updated_at' => $snapshot['updated_at'],
            'source' => $snapshot['source'],
            'label' => $snapshot['label'],
        ] + (($snapshot['stale'] ?? false) ? ['stale' => true] : []);
    }

    private function fromConfig(): ?array
    {
        $rates = $this->clean((array) config('exchange_rates.config', []));

        return $rates === [] ? null : ['base' => $this->base(), 'rates' => $rates, 'updated_at' => null, 'source' => 'config', 'label' => 'Fixed Rate'];
    }

    /**
     * Rates from the project's own FX store (the FxRateProvider the wallet overview already uses), one pair per configured quote.
     * Missing, stale (older than player_experience.wallet.fx_max_age_minutes) or non-positive rows are left out, never replaced.
     */
    private function fromFx(): ?array
    {
        $contract = 'App\\Services\\Fx\\FxRateProvider';
        if (! interface_exists($contract)) {
            return null;
        }

        $provider = app($contract);
        $base = $this->base();
        $maxAge = (int) config('player_experience.wallet.fx_max_age_minutes', 1440);
        $oldest = $maxAge > 0 ? Carbon::now()->subMinutes($maxAge) : null;
        $manual = (string) config('player_experience.fx.manual_source', 'manual_admin');

        $rates = [];
        $newest = null;
        $allManual = true;
        foreach ($this->quotes() as $quote) {
            $row = $provider->fetch($base, $quote);
            if ($row === null || ($oldest !== null && $row->capturedAt->lessThan($oldest))) {
                continue;
            }
            $value = $this->normalize(str_contains($row->rate, '.') ? rtrim(rtrim($row->rate, '0'), '.') : $row->rate);
            if ($value === null) {
                continue;
            }
            $rates[$quote] = $value;
            $allManual = $allManual && $row->source === $manual;
            if ($newest === null || $row->capturedAt->greaterThan($newest)) {
                $newest = $row->capturedAt;
            }
        }

        return $rates === [] ? null : [
            'base' => $base,
            'rates' => $rates,
            'updated_at' => $newest?->toDateString(),
            'source' => 'fx',
            'label' => $allManual ? 'Operator Rate' : 'Reference Rate',
        ];
    }

    private function fromHttp(): ?array
    {
        $url = $this->url();
        if ($url === '') {
            return null;
        }

        $ttl = max(0, (int) config('exchange_rates.http.cache_seconds', 900));
        // The key carries the settings that change the answer, so editing them takes effect at once.
        $key = 'exchange_rates.snapshot.'.md5($url.'|'.$this->base().'|'.implode(',', $this->quotes()));
        if ($ttl > 0) {
            $cached = Cache::get($key);
            if (is_array($cached)) {
                return $cached;
            }
            if ($cached === 'unavailable') {
                return null;
            }
        }

        $keep = max(0, (int) config('exchange_rates.http.stale_minutes', 1440));

        // One request refreshes the feed; the others in the same moment do not queue up behind it, and do not each open their own
        // outbound call when the cache expires (a burst of page views must not become a burst of requests to the rate source).
        // A cache store without lock support simply skips this and behaves as before.
        $lock = $this->refreshLock($key);
        if ($lock !== null && ! $lock->get()) {
            $last = $keep > 0 ? Cache::get($key.'.last_good') : null;

            return is_array($last) ? $last + ['stale' => true] : null;
        }

        try {
            $fresh = $this->fetch($url);
        } finally {
            $lock?->release();
        }

        if ($fresh !== null) {
            if ($keep > 0) {
                Cache::put($key.'.last_good', $fresh, $keep * 60);
            }
            if ($ttl > 0) {
                Cache::put($key, $fresh, $ttl);
            }

            return $fresh;
        }

        // The feed failed. The honest options are "nothing" or "the last real rate, with its own date, marked stale" — never a guess.
        $last = $keep > 0 ? Cache::get($key.'.last_good') : null;
        $stale = is_array($last) ? $last + ['stale' => true] : null;
        if ($ttl > 0) {
            Cache::put($key, $stale ?? 'unavailable', self::FAILURE_SECONDS);
        }

        return $stale;
    }

    private function refreshLock(string $key): ?\Illuminate\Contracts\Cache\Lock
    {
        try {
            // Held a little longer than the HTTP timeout, so a crashed worker cannot block refreshes for long.
            return Cache::lock($key.'.lock', max(5, (int) config('exchange_rates.http.timeout', 3) + 2));
        } catch (Throwable) {
            return null;
        }
    }

    private function fetch(string $url): ?array
    {
        try {
            $request = Http::acceptJson()->timeout((int) config('exchange_rates.http.timeout', 3));
            $token = (string) config('exchange_rates.http.token', '');
            if ($token !== '') {
                $request = $request->withToken($token);
            }

            $response = $request->get($url);
            if (! $response->successful()) {
                Log::warning('exchange_rates.fetch_failed', ['status' => $response->status()]);

                return null;
            }

            return $this->parse((array) $response->json());
        } catch (Throwable $e) {
            // Optional external feed: a network error must not break a page. Logged, never with the URL (it may carry a key).
            Log::warning('exchange_rates.fetch_failed', ['exception' => $e::class]);

            return null;
        }
    }

    /** @param  array<mixed>  $json */
    private function parse(array $json): ?array
    {
        $base = $this->base();
        $date = null;

        if ($json !== [] && array_is_list($json)) {
            $raw = [];
            foreach ($json as $row) {
                if (! is_array($row) || ! array_key_exists('quote', $row) || ! array_key_exists('rate', $row)) {
                    continue;   // a row that is not a rate row is skipped; if nothing usable is left there is no rate
                }
                if (isset($row['base']) && strtoupper((string) $row['base']) !== $base) {
                    return null;
                }
                $raw[(string) $row['quote']] = $row['rate'];
                $rowDate = $row['date'] ?? null;
                if (is_string($rowDate) && ($date === null || $rowDate > $date)) {
                    $date = $rowDate;
                }
            }
        } else {
            $given = Arr::get($json, (string) config('exchange_rates.http.base_path', 'base'));
            if (is_string($given) && strtoupper($given) !== $base) {
                return null;
            }
            $raw = (array) Arr::get($json, (string) config('exchange_rates.http.rates_path', 'rates'), []);
            $at = Arr::get($json, (string) config('exchange_rates.http.updated_at_path', 'date'));
            $date = is_string($at) ? $at : null;
        }

        $rates = $this->arrange($this->clean($raw));

        return $rates === [] ? null : [
            'base' => $base,
            'rates' => $rates,
            'updated_at' => $date,
            'source' => 'http',
            'label' => (bool) config('exchange_rates.http.live', false) ? 'Live Rate' : 'Reference Rate',
        ];
    }

    /**
     * Keep only the configured quote currencies, in the configured order.
     *
     * @param  array<string,string>  $rates
     * @return array<string,string>
     */
    private function arrange(array $rates): array
    {
        $wanted = $this->quotes();
        if ($wanted === []) {
            return $rates;
        }

        $out = [];
        foreach ($wanted as $code) {
            if (isset($rates[$code])) {
                $out[$code] = $rates[$code];
            }
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<string,string>
     */
    private function clean(array $raw): array
    {
        $out = [];
        foreach ($raw as $quote => $rate) {
            $code = strtoupper((string) $quote);
            $value = $this->normalize($rate);
            if ($value !== null && preg_match('/^[A-Z]{3,5}$/', $code) === 1) {
                $out[$code] = $value;
            }
        }

        return $out;
    }

    /** A positive decimal as a plain string (floats never reach the page in scientific notation). */
    private function normalize(mixed $rate): ?string
    {
        if (is_int($rate)) {
            $rate = (string) $rate;
        } elseif (is_float($rate)) {
            $rate = rtrim(rtrim(sprintf('%.10F', $rate), '0'), '.');
        } elseif (is_string($rate)) {
            $rate = trim($rate);
        } else {
            return null;
        }

        return preg_match('/^\d+(?:\.\d+)?$/', $rate) === 1 && bccomp($rate, '0', 10) === 1 ? $rate : null;
    }

    /** The configured quote currencies in display order; the base itself is never a quote. @return list<string> */
    private function quotes(): array
    {
        $list = array_values(array_unique(array_filter(array_map(
            static fn ($q): string => strtoupper(trim((string) $q)),
            (array) config('exchange_rates.quotes', []),
        ))));
        $base = $this->base();

        return array_values(array_filter($list, static fn (string $q): bool => $q !== $base));
    }

    private function base(): string
    {
        $configured = strtoupper(trim((string) config('exchange_rates.base', '')));

        return $configured !== '' ? $configured : Currency::site()->value;
    }

    /** exchange_rates.http.url when set; otherwise Frankfurter v2 for this base and these quotes. */
    private function url(): string
    {
        $configured = trim((string) config('exchange_rates.http.url', ''));
        if ($configured !== '') {
            return $configured;
        }

        $quotes = $this->quotes();

        return $quotes === [] ? '' : 'https://api.frankfurter.dev/v2/rates?base='.$this->base().'&quotes='.implode(',', $quotes);
    }
}
