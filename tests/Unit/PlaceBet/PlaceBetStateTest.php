<?php

declare(strict_types=1);

namespace Tests\Unit\PlaceBet;

use App\Services\PlaceBet\PlaceBetState;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Stringable;
use UnexpectedValueException;

final class PlaceBetStateTest extends TestCase
{
    private const GAME = ['slug' => 'speed-88'];

    public function test_an_open_draw_is_open_and_carries_the_servers_clock_and_the_time_left(): void
    {
        $now = new DateTimeImmutable('2026-12-03T08:52:17.250+00:00');
        $draw = (object) ['id' => 41, 'draw_number' => '128765', 'betting_close_at' => new DateTimeImmutable('2026-12-03T09:00:00.000+00:00')];

        $state = PlaceBetState::build(self::GAME, $this->board(['openDraw' => $draw, 'minStake' => '10.00', 'maxStake' => '5000.00']), $now, '฿ 1,250.00', 'THB', true, $this->text());

        $this->assertSame('speed-88', $state['game']);
        $this->assertTrue($state['open']);
        $this->assertNull($state['closed_reason']);
        $this->assertNull($state['closed_text']);
        $this->assertSame('2026-12-03T08:52:17.250+00:00', $state['server_time']);
        $this->assertSame(1796287937250, $state['server_time_ms']);
        $this->assertSame(41, $state['draw']['id']);
        $this->assertSame('128765', $state['draw']['draw_number']);
        $this->assertSame('2026-12-03T09:00:00.000+00:00', $state['draw']['betting_close_at']);
        $this->assertSame(1796288400000, $state['draw']['betting_close_at_ms']);
        $this->assertSame(462750, $state['draw']['milliseconds_left']);
        $this->assertSame(463, $state['draw']['seconds_left'], 'seconds are rounded up: 462.75 s left is 463 s');
        $this->assertSame('10.00', $state['min_stake']);
        $this->assertSame('5000.00', $state['max_stake']);
        $this->assertSame('THB', $state['currency']);
        $this->assertSame('฿ 1,250.00', $state['balance']);
    }

    public function test_a_game_without_an_open_draw_is_closed_with_the_lanes_reason_as_a_sentence(): void
    {
        $state = PlaceBetState::build(
            self::GAME,
            $this->board(['openDraw' => null, 'closedReason' => 'game_rules_unverified']),
            new DateTimeImmutable('2026-12-03T08:52:17+00:00'),
            null,
            'THB',
            true,
            $this->text(['closed_game_rules_unverified' => 'This game is being set up and is not open for betting yet.']),
        );

        $this->assertFalse($state['open']);
        $this->assertSame('game_rules_unverified', $state['closed_reason']);
        $this->assertSame('This game is being set up and is not open for betting yet.', $state['closed_text']);
        $this->assertNull($state['draw']);
        $this->assertNull($state['balance']);
    }

    public function test_a_reason_without_a_translation_gets_the_generic_closed_sentence(): void
    {
        $state = PlaceBetState::build(
            self::GAME,
            $this->board(['openDraw' => null, 'closedReason' => 'a_reason_nobody_translated']),
            new DateTimeImmutable('2026-12-03T08:52:17+00:00'),
            null,
            null,
            true,
            $this->text(['closed_default' => 'Betting is not open for this game right now.']),
        );

        $this->assertSame('a_reason_nobody_translated', $state['closed_reason']);
        $this->assertSame('Betting is not open for this game right now.', $state['closed_text']);
    }

    public function test_a_closed_board_with_no_reason_is_no_open_draw(): void
    {
        // GLO L6's controller gives no lane reason: a game with no open draw is simply waiting for the next one.
        $state = PlaceBetState::build(self::GAME, $this->board(['openDraw' => null]), new DateTimeImmutable('2026-12-03T08:52:17+00:00'), null, null, true, $this->text(['closed_game_no_open_draw' => 'No draw is open right now.']));

        $this->assertFalse($state['open']);
        $this->assertSame(PlaceBetState::DEFAULT_CLOSED_REASON, $state['closed_reason']);
        $this->assertSame('No draw is open right now.', $state['closed_text']);
    }

    public function test_a_draw_whose_close_time_has_passed_since_the_board_was_read_is_closed(): void
    {
        $draw = (object) ['id' => 41, 'draw_number' => '128765', 'betting_close_at' => new DateTimeImmutable('2026-12-03T08:52:17.000+00:00')];

        $state = PlaceBetState::build(self::GAME, $this->board(['openDraw' => $draw]), new DateTimeImmutable('2026-12-03T08:52:17.001+00:00'), null, null, true, $this->text());

        $this->assertFalse($state['open']);
        $this->assertSame('game_no_open_draw', $state['closed_reason']);
        $this->assertSame(0, $state['draw']['milliseconds_left']);
        $this->assertSame(0, $state['draw']['seconds_left']);
    }

    public function test_the_last_milliseconds_of_a_draw_still_count_as_open(): void
    {
        $draw = (object) ['id' => 41, 'draw_number' => '128765', 'betting_close_at' => new DateTimeImmutable('2026-12-03T08:52:17.400+00:00')];

        $state = PlaceBetState::build(self::GAME, $this->board(['openDraw' => $draw]), new DateTimeImmutable('2026-12-03T08:52:17.000+00:00'), null, null, true, $this->text());

        $this->assertTrue($state['open']);
        $this->assertSame(400, $state['draw']['milliseconds_left']);
        $this->assertSame(1, $state['draw']['seconds_left']);
    }

    public function test_the_local_preview_is_never_open(): void
    {
        $draw = (object) ['id' => null, 'draw_number' => 'PREVIEW', 'betting_close_at' => new DateTimeImmutable('2026-12-03T09:00:00+00:00')];

        $state = PlaceBetState::build(self::GAME, $this->board(['openDraw' => $draw, 'preview' => true]), new DateTimeImmutable('2026-12-03T08:52:17+00:00'), null, null, true, $this->text(['preview_notice' => 'Preview mode.']));

        $this->assertFalse($state['open']);
        $this->assertSame('preview', $state['closed_reason']);
        $this->assertSame('Preview mode.', $state['closed_text']);
        $this->assertNull($state['draw']['id']);
    }

    public function test_a_page_with_nowhere_to_send_its_slip_is_never_open(): void
    {
        $draw = (object) ['id' => 41, 'draw_number' => '128765', 'betting_close_at' => new DateTimeImmutable('2026-12-03T09:00:00+00:00')];

        $state = PlaceBetState::build(self::GAME, $this->board(['openDraw' => $draw]), new DateTimeImmutable('2026-12-03T08:52:17+00:00'), null, null, false, $this->text(['closed_purchase_unavailable' => 'Not from this page.']));

        $this->assertFalse($state['open']);
        $this->assertSame('purchase_unavailable', $state['closed_reason']);
        $this->assertSame('Not from this page.', $state['closed_text']);
    }

    public function test_a_draw_without_a_close_time_is_open_and_has_no_countdown_figures(): void
    {
        $draw = (object) ['id' => 7, 'draw_number' => 'X-7', 'betting_close_at' => null];

        $state = PlaceBetState::build(self::GAME, $this->board(['openDraw' => $draw]), new DateTimeImmutable('2026-12-03T08:52:17+00:00'), null, null, true, $this->text());

        $this->assertTrue($state['open']);
        $this->assertNull($state['draw']['betting_close_at']);
        $this->assertNull($state['draw']['betting_close_at_ms']);
        $this->assertNull($state['draw']['milliseconds_left']);
        $this->assertNull($state['draw']['seconds_left']);
    }

    public function test_stake_bounds_may_be_text_numbers_or_stringable_and_nothing_else(): void
    {
        $now = new DateTimeImmutable('2026-12-03T08:52:17+00:00');
        $money = new class implements Stringable
        {
            public function __toString(): string
            {
                return '25.00';
            }
        };

        $state = PlaceBetState::build(self::GAME, $this->board(['minStake' => $money, 'maxStake' => 1000]), $now, null, null, true, $this->text());

        $this->assertSame('25.00', $state['min_stake']);
        $this->assertSame('1000', $state['max_stake']);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('minStake must be text or a number, array given');

        PlaceBetState::build(self::GAME, $this->board(['minStake' => ['10']]), $now, null, null, true, $this->text());
    }

    public function test_an_open_draw_that_is_not_an_object_is_refused_not_guessed(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('openDraw must be an object or null, string given');

        PlaceBetState::build(self::GAME, $this->board(['openDraw' => '41']), new DateTimeImmutable('2026-12-03T08:52:17+00:00'), null, null, true, $this->text());
    }

    public function test_a_close_time_that_is_not_a_date_is_refused_not_guessed(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('betting_close_at must be a date or null, string given');

        PlaceBetState::build(self::GAME, $this->board(['openDraw' => (object) ['id' => 1, 'draw_number' => '1', 'betting_close_at' => '2026-12-03 09:00:00']]), new DateTimeImmutable('2026-12-03T08:52:17+00:00'), null, null, true, $this->text());
    }

    public function test_the_glo_board_is_taken_from_the_data_of_its_own_page(): void
    {
        $draw = (object) ['id' => 3, 'draw_number' => '20261201', 'betting_close_at' => null];

        $board = PlaceBetState::boardFromViewData([
            'user' => 'ignored',
            'bettingCurrency' => 'THB-object',
            'wallet' => 'wallet-object',
            'openDraw' => $draw,
            'marketOptions' => ['two_top' => ['label' => '2D', 'digits' => 2, 'multiplier' => 90]],
            'lastResults' => [['draw_number' => 'not carried']],
            'liveFeed' => [['player' => 'not carried']],
        ]);

        $this->assertSame($draw, $board['openDraw']);
        $this->assertSame('wallet-object', $board['wallet']);
        $this->assertSame('THB-object', $board['bettingCurrency']);
        $this->assertSame([], $board['lastResults'], 'the state does not carry the results panel');
        $this->assertSame([], $board['liveFeed'], 'the state does not carry the live feed');
        $this->assertFalse($board['preview']);
    }

    public function test_page_data_that_lacks_a_value_the_state_reads_is_refused(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('did not carry the "wallet" key');

        PlaceBetState::boardFromViewData(['bettingCurrency' => null, 'openDraw' => null, 'marketOptions' => []]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function board(array $overrides = []): array
    {
        return $overrides + [
            'bettingCurrency' => null,
            'wallet' => null,
            'openDraw' => null,
            'marketOptions' => [],
            'lastResults' => [],
            'liveFeed' => [],
        ];
    }

    /**
     * A translator like the controller's: a key with a translation gives it, any other gives the default it was
     * asked with.
     *
     * @param  array<string, string>  $translations
     * @return Closure(string, string): string
     */
    private function text(array $translations = []): Closure
    {
        return static fn (string $key, string $default): string => $translations[$key] ?? $default;
    }
}
