<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Enums\BetStatus;
use App\Enums\Currency;
use App\Enums\DepositStatus;
use App\Enums\PaymentMethod;
use App\Enums\WithdrawalStatus;
use App\Events\BetPlaced;
use App\Events\DepositStatusUpdated;
use App\Events\WithdrawalStatusUpdated;
use App\Listeners\Analytics\TrackBetConversion;
use App\Listeners\Analytics\TrackDepositConversion;
use App\Listeners\Analytics\TrackWithdrawalConversion;
use App\Models\Bet;
use App\Models\Deposit;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Analytics\ConversionEvent;
use App\Services\Analytics\ConversionTracker;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The GA4 conversion chain, measured from a row save to the HTTP request that leaves for Google.
 *
 * WHY THIS FILE EXISTS
 * The three listeners (TrackBet/Deposit/WithdrawalConversion) were registered, and nothing tested
 * them. Run for real with analytics switched on, a bet, a confirmed deposit and a withdrawal produced
 * ZERO jobs. Three separate defects stood in the way and each one was invisible on its own because
 * every layer swallows its own failures on purpose:
 *
 *   1. config('services.analytics') did not exist, so ConversionTracker::enabled() was false for
 *      every possible environment, and the env names the code's comments tell an operator to set
 *      were read by nothing.
 *   2. The listeners cast model attributes with (string). `currency` and `method` are enums, so the
 *      cast threw an Error, and the listener's catch (Throwable) discarded it. They also read a
 *      `reference` attribute that none of the three models has (bet_number / reference_number).
 *   3. WithdrawalStatusUpdated fires on every status change, so one withdrawal would have been
 *      counted once per state it passed through.
 *
 * DatabaseTruncation, not RefreshDatabase: the events declare $afterCommit, and inside the wrapping
 * transaction RefreshDatabase holds open that callback never fires, so the suite would report the
 * quietest possible result for the wrongest reason (MoneyChainRealtimeTest explains the same trap).
 */
final class ConversionChainTest extends TestCase
{
    use DatabaseTruncation;

    private const BROWSER_CLIENT_ID = '111111111.222222222';

    /** Analytics switched on, GA4 reachable (faked), and nothing else assumed. */
    private function analyticsOn(): void
    {
        Config::set('services.analytics.enabled', true);
        Config::set('services.analytics.ga4_measurement_id', 'G-TEST123');
        Config::set('services.analytics.ga4_api_secret', 'test-secret');
        Config::set('services.analytics.identity_salt', 'test-salt');

        Http::fake(['https://www.google-analytics.com/*' => Http::response('', 204)]);
    }

    /**
     * The player's own browser request: the only place a GA client id exists (the _ga cookie).
     * The queue runs sync under phpunit.xml, so the listener and the tracker see this request.
     */
    private function asThePlayersBrowser(): void
    {
        app()->instance('request', Request::create('/', 'POST', [], ['_ga' => 'GA1.1.'.self::BROWSER_CLIENT_ID]));
    }

    /**
     * What actually left for Google, decoded.
     *
     * @return list<array{name: string, params: array<string, mixed>, client_id: string}>
     */
    private function sent(): array
    {
        $out = [];

        foreach (Http::recorded() as [$request]) {
            $body = json_decode($request->body(), true);

            $out[] = [
                'name' => (string) ($body['events'][0]['name'] ?? ''),
                'params' => (array) ($body['events'][0]['params'] ?? []),
                'client_id' => (string) ($body['client_id'] ?? ''),
            ];
        }

        return $out;
    }

    /** @return list<string> */
    private function sentNames(): array
    {
        return array_column($this->sent(), 'name');
    }

    #[Test]
    public function the_analytics_config_block_exists_and_is_off_by_default(): void
    {
        $config = config('services.analytics');

        $this->assertIsArray($config, 'config/services.php has no analytics block; nothing an operator sets can reach the code');

        foreach (['enabled', 'ga4_measurement_id', 'ga4_api_secret', 'gtm_container_id', 'meta_pixel_id', 'identity_salt', 'respect_consent', 'timeout_seconds'] as $key) {
            $this->assertArrayHasKey($key, $config, 'services.analytics.'.$key.' is read by the analytics code but not defined');
        }

        $this->assertFalse($config['enabled'], 'analytics must ship OFF; phpunit.xml pins ANALYTICS_ENABLED=false so a developer .env cannot turn it on in the suite');
        $this->assertFalse(app(ConversionTracker::class)->enabled());
    }

    #[Test]
    public function the_three_listeners_are_registered_for_their_events(): void
    {
        // However they are registered (discovery or a $listen map), the registry must name them.
        $raw = app('events')->getRawListeners();

        $expected = [
            BetPlaced::class => TrackBetConversion::class,
            DepositStatusUpdated::class => TrackDepositConversion::class,
            WithdrawalStatusUpdated::class => TrackWithdrawalConversion::class,
        ];

        foreach ($expected as $event => $listener) {
            $registered = [];

            foreach ($raw[$event] ?? [] as $entry) {
                $class = is_array($entry) ? ($entry[0] ?? null) : $entry;

                if (is_string($class)) {
                    $registered[] = preg_replace('/@handle$/', '', $class);
                }
            }

            $this->assertContains($listener, $registered, $listener.' is not registered for '.$event);
        }
    }

    #[Test]
    public function a_bet_that_becomes_active_sends_exactly_one_bet_placed_conversion(): void
    {
        $this->analyticsOn();
        $this->asThePlayersBrowser();

        $bet = Bet::factory()->create(['status' => BetStatus::Pending]);

        $this->assertSame([], $this->sent(), 'a bet that is only being created is not a placed bet');

        $bet->forceFill(['status' => BetStatus::Active])->save();

        $sent = $this->sent();

        $this->assertCount(1, $sent, 'expected one bet_placed conversion, got: '.json_encode($this->sentNames()));
        $this->assertSame('bet_placed', $sent[0]['name']);
        $this->assertSame(self::BROWSER_CLIENT_ID, $sent[0]['client_id'], 'the player\'s own GA client id must be what the conversion is attributed to');

        $params = $sent[0]['params'];

        $this->assertSame($bet->bet_number, $params['transaction_id'] ?? null, 'the reference is the bet_number column');
        $this->assertSame(Currency::THB->value, $params['currency'] ?? null);
        $this->assertEqualsWithDelta((float) $bet->stake_amount, (float) ($params['value'] ?? -1), 0.001, 'the value is the stake');
        $this->assertSame($bet->draw->type->value, $params['lane'] ?? null, 'the lane is the draw type (2d / 3d / tod / run)');
        $this->assertSame(
            substr(hash_hmac('sha256', (string) $bet->user_id, 'test-salt'), 0, 32),
            $params['player_ref'] ?? null,
            'the player is identified only by the salted HMAC, never by id',
        );
        $this->assertArrayNotHasKey('user_id', $params);
    }

    #[Test]
    public function a_confirmed_deposit_sends_deposit_and_first_deposit_and_a_later_one_only_deposit(): void
    {
        $this->analyticsOn();
        $this->asThePlayersBrowser();

        $user = User::factory()->create();

        $one = Deposit::factory()->create(['user_id' => $user->id, 'status' => DepositStatus::Pending, 'method' => PaymentMethod::PromptPay]);
        $this->assertSame([], $this->sent(), 'a pending deposit is not revenue');

        $one->forceFill(['status' => DepositStatus::Confirmed])->save();

        $this->assertSame(['deposit', 'first_deposit'], $this->sentNames(), 'the first deposit sends both events');

        $first = $this->sent()[0]['params'];
        $this->assertSame($one->reference_number, $first['transaction_id'] ?? null, 'the reference is the reference_number column');
        $this->assertSame('THB', $first['currency'] ?? null);
        $this->assertEqualsWithDelta(1000.0, (float) ($first['value'] ?? -1), 0.001);
        $this->assertSame('promptpay', $first['method'] ?? null, 'a Thai rail must survive the method allowlist');

        $two = Deposit::factory()->create(['user_id' => $user->id, 'status' => DepositStatus::Pending]);
        $two->forceFill(['status' => DepositStatus::Confirmed])->save();

        $this->assertSame(['deposit', 'first_deposit', 'deposit'], $this->sentNames(), 'the second confirmed deposit is a deposit, not a first deposit');

        $failed = Deposit::factory()->create(['user_id' => $user->id, 'status' => DepositStatus::Pending]);
        $failed->forceFill(['status' => DepositStatus::Failed])->save();

        $this->assertCount(3, $this->sent(), 'a failed deposit must not be counted');
    }

    #[Test]
    public function a_withdrawal_is_counted_once_however_many_states_it_passes_through(): void
    {
        $this->analyticsOn();
        $this->asThePlayersBrowser();

        $withdrawal = Withdrawal::factory()->create(['status' => WithdrawalStatus::Pending]);

        $this->assertSame([], $this->sent(), 'the row is created Pending; the lane publishes on update, so nothing is sent yet');

        foreach ([WithdrawalStatus::UnderReview, WithdrawalStatus::Approved, WithdrawalStatus::Processing, WithdrawalStatus::Completed] as $status) {
            $withdrawal->forceFill(['status' => $status])->save();
        }

        $sent = $this->sent();

        $this->assertCount(1, $sent, 'one withdrawal, four status changes, expected one conversion, got: '.json_encode($this->sentNames()));
        $this->assertSame('withdrawal_requested', $sent[0]['name']);
        $this->assertSame($withdrawal->reference_number, $sent[0]['params']['transaction_id'] ?? null);
        $this->assertSame('bank_transfer', $sent[0]['params']['method'] ?? null);
        $this->assertSame('THB', $sent[0]['params']['currency'] ?? null);

        $other = Withdrawal::factory()->create(['status' => WithdrawalStatus::Pending]);
        $other->forceFill(['status' => WithdrawalStatus::Approved])->save();

        $this->assertSame(['withdrawal_requested', 'withdrawal_requested'], $this->sentNames(), 'a different withdrawal is its own conversion');
    }

    #[Test]
    public function a_withdrawal_that_moved_while_analytics_was_off_is_counted_when_it_next_moves_after_it_is_on(): void
    {
        $withdrawal = Withdrawal::factory()->create(['status' => WithdrawalStatus::Pending]);

        // Off: the first change must not spend the once-only key.
        Config::set('services.analytics.enabled', false);
        Http::fake();
        $withdrawal->forceFill(['status' => WithdrawalStatus::UnderReview])->save();
        Http::assertNothingSent();

        $this->analyticsOn();
        $this->asThePlayersBrowser();
        $withdrawal->forceFill(['status' => WithdrawalStatus::Approved])->save();

        $this->assertSame(['withdrawal_requested'], $this->sentNames());
    }

    #[Test]
    public function nothing_is_sent_while_analytics_is_off_even_if_the_ids_are_filled_in(): void
    {
        $this->analyticsOn();
        Config::set('services.analytics.enabled', false);
        $this->asThePlayersBrowser();

        $bet = Bet::factory()->create(['status' => BetStatus::Pending]);
        $bet->forceFill(['status' => BetStatus::Active])->save();

        $deposit = Deposit::factory()->create(['status' => DepositStatus::Pending]);
        $deposit->forceFill(['status' => DepositStatus::Confirmed])->save();

        $withdrawal = Withdrawal::factory()->create(['status' => WithdrawalStatus::Pending]);
        $withdrawal->forceFill(['status' => WithdrawalStatus::Approved])->save();

        Http::assertNothingSent();
    }

    #[Test]
    public function known_limitation_a_conversion_with_no_browser_identity_is_not_sent(): void
    {
        // PINNED ON PURPOSE, NOT PRAISED. Ga4MeasurementProtocol::payload() refuses to send an
        // event that has neither a client id nor a session id, and the identity is read from the
        // CURRENT request (_ga cookie / session). A queue worker, a payment-provider webhook or an
        // admin approving a deposit has no such request, so in production most conversions would be
        // dropped here even with everything above fixed. ConversionTracker::identity()'s comment says
        // the opposite ("the event is still sent"), which is why this is written down as a test.
        // Making these conversions reach Google needs a decision on where the player's client id
        // comes from (stored per player, or a pseudonymous fallback); when that lands, change this.
        $this->analyticsOn();

        $bet = Bet::factory()->create(['status' => BetStatus::Pending]);
        $bet->forceFill(['status' => BetStatus::Active])->save();

        $this->assertSame([], $this->sent());
    }

    #[Test]
    public function every_payment_method_the_application_has_survives_the_method_allowlist(): void
    {
        foreach (PaymentMethod::cases() as $case) {
            $params = ConversionEvent::make(ConversionEvent::DEPOSIT, ['method' => $case->value])->params();

            $this->assertSame(
                $case->value,
                $params['method'] ?? null,
                'PaymentMethod::'.$case->name.' ('.$case->value.') is dropped by ConversionEvent, so its deposits lose the method dimension',
            );
        }
    }

    #[Test]
    public function text_reads_enums_scalars_and_nothing_else_without_throwing(): void
    {
        $this->assertSame('THB', ConversionTracker::text(Currency::THB));
        $this->assertSame('bank_transfer', ConversionTracker::text(PaymentMethod::BankTransfer));
        $this->assertSame('BET-1', ConversionTracker::text('BET-1'));
        $this->assertSame('42', ConversionTracker::text(42));
        $this->assertSame('', ConversionTracker::text(null));
        $this->assertSame('', ConversionTracker::text(['a']));
        $this->assertSame('', ConversionTracker::text(new \stdClass));
    }
}
