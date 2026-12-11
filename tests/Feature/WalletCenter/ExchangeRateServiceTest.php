<?php

declare(strict_types=1);

namespace Tests\Feature\WalletCenter;

use App\Services\Wallet\ExchangeRateService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The rate source is optional and never invented: no driver, a failed call, a wrong base or a bad payload all mean "no rate".
 * Needs no database.
 */
final class ExchangeRateServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'exchange_rates.driver' => 'http',
            'exchange_rates.base' => 'THB',
            'exchange_rates.quotes' => ['USD', 'BDT'],
            'exchange_rates.primary_quote' => '',
            'exchange_rates.http.url' => 'https://rates.example.test/latest',
            'exchange_rates.http.token' => '',
            'exchange_rates.http.cache_seconds' => 900,
            'exchange_rates.http.stale_minutes' => 1440,
        ]);
    }

    public function test_driver_none_means_no_rate_and_no_outbound_call(): void
    {
        Http::fake();
        config(['exchange_rates.driver' => 'none']);

        $this->assertNull($this->service()->snapshot());
        $this->assertNull($this->service()->primary());
        Http::assertNothingSent();
    }

    public function test_fixed_rates_are_read_from_config(): void
    {
        config(['exchange_rates.driver' => 'config', 'exchange_rates.config' => ['USD' => '0.0275', 'BDT' => '3.9']]);

        $primary = $this->service()->primary();

        $this->assertSame('THB', $primary['base']);
        $this->assertSame('USD', $primary['quote']);
        $this->assertSame('0.0275', $primary['rate']);
    }

    public function test_object_payload_is_parsed_and_cached(): void
    {
        Http::fake(['*' => Http::response(['base' => 'THB', 'date' => '2026-11-19', 'rates' => ['USD' => 0.0277, 'BDT' => 3.4, 'XXX' => 9]], 200)]);

        $first = $this->service()->snapshot();
        $second = $this->service()->snapshot();

        $this->assertSame('THB', $first['base']);
        $this->assertSame(['USD', 'BDT'], array_keys($first['rates']), 'only the configured quotes, in the configured order');
        $this->assertSame('0.0277', $first['rates']['USD']);
        $this->assertSame('2026-11-19', $first['updated_at']);
        $this->assertSame($first, $second);
        Http::assertSentCount(1);
    }

    public function test_list_payload_is_parsed(): void
    {
        Http::fake(['*' => Http::response([
            ['date' => '2026-11-19', 'base' => 'THB', 'quote' => 'USD', 'rate' => 0.0277],
            ['date' => '2026-11-19', 'base' => 'THB', 'quote' => 'BDT', 'rate' => 3.4],
        ], 200)]);

        $snapshot = $this->service()->snapshot();

        $this->assertSame('0.0277', $snapshot['rates']['USD']);
        $this->assertSame('3.4', $snapshot['rates']['BDT']);
    }

    public function test_a_payload_for_a_different_base_is_refused(): void
    {
        Http::fake(['*' => Http::response(['base' => 'USD', 'date' => '2026-11-19', 'rates' => ['BDT' => 120]], 200)]);

        $this->assertNull($this->service()->snapshot());
    }

    public function test_zero_negative_and_non_numeric_rates_are_dropped(): void
    {
        Http::fake(['*' => Http::response(['base' => 'THB', 'date' => '2026-11-19', 'rates' => ['USD' => 0, 'BDT' => -3.4]], 200)]);

        $snapshot = $this->service()->snapshot();

        $this->assertTrue($snapshot === null || $snapshot['rates'] === []);
        $this->assertNull($this->service()->primary());
    }

    public function test_a_failing_feed_gives_no_rate_and_does_not_throw(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->assertNull($this->service()->snapshot());
    }

    public function test_a_connection_error_gives_no_rate_and_does_not_throw(): void
    {
        Http::fake(static function (): never {
            throw new \Illuminate\Http\Client\ConnectionException('down');
        });

        $this->assertNull($this->service()->snapshot());
    }

    public function test_when_the_feed_fails_the_last_real_rate_is_shown_marked_stale(): void
    {
        // cache_seconds = 0 so every call goes to the feed; the last good value is kept separately.
        config(['exchange_rates.http.cache_seconds' => 0]);

        // One fake with a sequence: a second Http::fake() would NOT replace the first (the first matching stub wins).
        Http::fake(['*' => Http::sequence()
            ->push(['base' => 'THB', 'date' => '2026-11-19', 'rates' => ['USD' => 0.0277]], 200)
            ->push('down', 503)]);

        $this->assertSame('0.0277', $this->service()->snapshot()['rates']['USD']);
        $stale = $this->service()->snapshot();

        $this->assertSame('0.0277', $stale['rates']['USD']);
        $this->assertTrue($stale['stale'] ?? false);
    }

    public function test_stale_minutes_zero_never_shows_an_old_rate(): void
    {
        config(['exchange_rates.http.cache_seconds' => 0, 'exchange_rates.http.stale_minutes' => 0]);

        Http::fake(['*' => Http::sequence()
            ->push(['base' => 'THB', 'date' => '2026-11-19', 'rates' => ['USD' => 0.0277]], 200)
            ->push('down', 503)]);

        $this->assertNotNull($this->service()->snapshot());
        $this->assertNull($this->service()->snapshot());
    }

    public function test_the_token_is_sent_only_to_the_configured_url(): void
    {
        config(['exchange_rates.http.token' => 'secret-token']);
        Http::fake(['*' => Http::response(['base' => 'THB', 'date' => '2026-11-19', 'rates' => ['USD' => 0.0277]], 200)]);

        $this->service()->snapshot();

        Http::assertSent(static fn ($request): bool => $request->url() === 'https://rates.example.test/latest'
            && $request->hasHeader('Authorization', 'Bearer secret-token'));
    }

    private function service(): ExchangeRateService
    {
        return new ExchangeRateService();
    }
}
