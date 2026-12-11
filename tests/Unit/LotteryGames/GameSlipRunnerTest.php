<?php

declare(strict_types=1);

namespace Tests\Unit\LotteryGames;

use App\Exceptions\BetPurchaseException;
use App\Exceptions\FinancialException;
use App\Exceptions\LotteryGameException;
use App\Services\LotteryGames\GameSlipRunner;
use Closure;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GameSlipRunnerTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $placed = [];

    protected function setUp(): void
    {
        $this->placed = [];
    }

    public function test_every_line_is_bought_under_its_own_derived_key_and_the_report_adds_up(): void
    {
        $report = $this->runner()->place('speed_88', 41, $this->lines(), 'slip-abc-123');

        $this->assertSame('speed_88', $report['game_code']);
        $this->assertSame(41, $report['draw_id']);
        $this->assertSame(3, $report['requested']);
        $this->assertSame(3, $report['purchased']);
        $this->assertSame(0, $report['replayed']);
        $this->assertSame(0, $report['refused']);
        $this->assertSame('175.00', $report['total_charged']);
        $this->assertSame('THB', $report['currency']);
        $this->assertSame(['purchased', 'purchased', 'purchased'], array_column($report['items'], 'outcome'));
        $this->assertSame([0, 1, 2], array_column($report['items'], 'index'));

        $keys = array_column($this->placed, 'key');

        $this->assertCount(3, array_unique($keys));

        foreach ($keys as $key) {
            $this->assertSame(64, strlen($key));
            $this->assertSame(1, preg_match('/^[0-9a-f]{64}$/', $key));
        }

        $this->assertSame($keys, array_column($report['items'], 'idempotency_key'));
        $this->assertSame([41, 41, 41], array_column($this->placed, 'drawId'));
    }

    public function test_sending_the_same_slip_again_derives_the_same_keys_and_another_slip_does_not(): void
    {
        $this->runner()->place('speed_88', 41, $this->lines(), 'slip-abc-123');
        $first = array_column($this->placed, 'key');

        $this->placed = [];
        $this->runner()->place('speed_88', 41, $this->lines(), 'slip-abc-123');
        $again = array_column($this->placed, 'key');

        $this->placed = [];
        $this->runner()->place('speed_88', 41, $this->lines(), 'slip-other-456');
        $other = array_column($this->placed, 'key');

        $this->assertSame($first, $again);
        $this->assertCount(0, array_intersect($first, $other));
    }

    public function test_the_number_the_stake_and_the_position_are_part_of_the_key(): void
    {
        $base = ['bet_type' => 'exact_4d', 'number' => '1234', 'stake' => '50.00'];

        $this->runner()->place('speed_88', 41, [
            $base,
            ['number' => '1235'] + $base,
            ['stake' => '60.00'] + $base,
            $base,
        ], 'slip-abc-123');

        $this->assertCount(4, array_unique(array_column($this->placed, 'key')));
    }

    public function test_a_line_that_was_already_bought_is_a_replay_and_is_not_charged_again(): void
    {
        $runner = new GameSlipRunner(
            place: fn (string $game, string $type, string $number, string $stake, int $draw, string $key): array => $this->receipt($number, $stake, $number === '1234' ? 'replayed' : 'accepted'),
            quote: $this->noQuote(),
            maxLines: 50,
            currency: 'THB',
        );

        $report = $runner->place('speed_88', 41, $this->lines(), 'slip-abc-123');

        $this->assertSame(2, $report['purchased']);
        $this->assertSame(1, $report['replayed']);
        $this->assertSame(['replayed', 'purchased', 'purchased'], array_column($report['items'], 'outcome'));
        $this->assertSame('125.00', $report['total_charged']);
    }

    public function test_a_line_refused_by_the_lane_is_reported_and_the_other_lines_go_on(): void
    {
        $runner = new GameSlipRunner(
            place: function (string $game, string $type, string $number, string $stake, int $draw, string $key): array {
                if ($number === '5678') {
                    throw LotteryGameException::liabilityExceeded('game_liability_exceeded', ['number' => $number]);
                }

                return $this->receipt($number, $stake);
            },
            quote: $this->noQuote(),
            maxLines: 50,
            currency: 'THB',
        );

        $report = $runner->place('speed_88', 41, $this->lines(), 'slip-abc-123');

        $this->assertSame(2, $report['purchased']);
        $this->assertSame(1, $report['refused']);
        $this->assertSame(['purchased', 'refused', 'purchased'], array_column($report['items'], 'outcome'));
        $this->assertSame('game_liability_exceeded', $report['items'][1]['reason_code']);
        $this->assertNull($report['items'][1]['bet_id']);
        $this->assertNull($report['items'][0]['reason']);
        $this->assertSame('150.00', $report['total_charged']);
    }

    public function test_a_refusal_of_the_existing_purchase_pipeline_is_a_line_outcome_too(): void
    {
        $runner = new GameSlipRunner(
            place: function (string $game, string $type, string $number, string $stake, int $draw, string $key): array {
                throw BetPurchaseException::drawUnavailable($draw, 'closed');
            },
            quote: $this->noQuote(),
            maxLines: 50,
            currency: 'THB',
        );

        $report = $runner->place('speed_88', 41, $this->lines(), 'slip-abc-123');

        $this->assertSame(3, $report['refused']);
        $this->assertSame(0, $report['purchased']);
        $this->assertSame(['refused', 'refused', 'refused'], array_column($report['items'], 'outcome'));
        $this->assertSame('0.00', $report['total_charged']);
        $this->assertNotNull($report['items'][0]['reason_code']);
    }

    public function test_the_real_money_switch_is_a_refusal_but_any_other_financial_fault_propagates(): void
    {
        $off = new GameSlipRunner(
            place: function (): array {
                throw FinancialException::withCode('real_money_disabled', 'Real money is off.');
            },
            quote: $this->noQuote(),
            maxLines: 50,
            currency: 'THB',
        );

        $report = $off->place('speed_88', 41, $this->lines(), 'slip-abc-123');

        $this->assertSame(3, $report['refused']);
        $this->assertSame('real_money_disabled', $report['items'][0]['reason_code']);

        $broken = new GameSlipRunner(
            place: function (): array {
                throw FinancialException::withCode('ledger_unbalanced', 'The ledger does not balance.');
            },
            quote: $this->noQuote(),
            maxLines: 50,
            currency: 'THB',
        );

        $this->expectException(FinancialException::class);

        $broken->place('speed_88', 41, $this->lines(), 'slip-abc-123');
    }

    public function test_an_infrastructure_fault_is_not_a_refusal_and_reaches_the_caller_untouched(): void
    {
        $runner = new GameSlipRunner(
            place: function (): array {
                throw new RuntimeException('SQLSTATE[HY000]: connection lost');
            },
            quote: $this->noQuote(),
            maxLines: 50,
            currency: 'THB',
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SQLSTATE[HY000]: connection lost');

        $runner->place('speed_88', 41, $this->lines(), 'slip-abc-123');
    }

    public function test_an_empty_slip_and_an_oversized_slip_are_refused_as_a_whole_before_anything_is_bought(): void
    {
        try {
            $this->runner(maxLines: 2)->place('speed_88', 41, $this->lines(), 'slip-abc-123');
            $this->fail('A slip over the cap must be refused.');
        } catch (BetPurchaseException $e) {
            $this->assertStringContainsString('bulk_selection_cap', $e->getMessage());
        }

        $this->assertCount(0, $this->placed);

        $this->expectException(BetPurchaseException::class);

        $this->runner()->place('speed_88', 41, [], 'slip-abc-123');
    }

    public function test_a_quote_prices_every_line_and_totals_only_the_sellable_ones(): void
    {
        $runner = new GameSlipRunner(
            place: $this->noPlace(),
            quote: function (string $game, string $type, string $number, string $stake): array {
                if ($number === '5678') {
                    return ['number' => $number, 'stake' => $stake, 'sellable' => false, 'reason' => 'game_liability_exceeded', 'potential_payout' => '0.00'];
                }

                if ($number === '9') {
                    throw LotteryGameException::invalidNumber('game_number_invalid', ['number' => $number]);
                }

                return ['number' => $number, 'stake' => $stake, 'sellable' => true, 'reason' => 'sellable', 'potential_payout' => bcmul($stake, '90', 2)];
            },
            maxLines: 50,
            currency: 'THB',
        );

        $report = $runner->quote('speed_88', [
            ['bet_type' => 'exact_4d', 'number' => '1234', 'stake' => '50.00'],
            ['bet_type' => 'exact_4d', 'number' => '5678', 'stake' => '100.00'],
            ['bet_type' => 'exact_4d', 'number' => '9', 'stake' => '25.00'],
            ['bet_type' => 'exact_4d', 'number' => '4321', 'stake' => '25.00'],
        ]);

        $this->assertSame(4, $report['requested']);
        $this->assertSame(2, $report['sellable']);
        $this->assertSame(2, $report['refused']);
        $this->assertSame('75.00', $report['total_stake']);
        $this->assertSame('6750.00', $report['total_potential_payout']);
        $this->assertSame([true, false, false, true], array_column($report['items'], 'sellable'));
        $this->assertSame([null, 'game_liability_exceeded', 'game_number_invalid', null], array_column($report['items'], 'reason_code'));
        $this->assertSame('4500.00', $report['items'][0]['potential_payout']);
        $this->assertNull($report['items'][1]['potential_payout']);
    }

    /**
     * @return list<array{bet_type: string, number: string, stake: string}>
     */
    private function lines(): array
    {
        return [
            ['bet_type' => 'exact_4d', 'number' => '1234', 'stake' => '50.00'],
            ['bet_type' => 'exact_4d', 'number' => '5678', 'stake' => '25.00'],
            ['bet_type' => 'exact_4d', 'number' => '9012', 'stake' => '100.00'],
        ];
    }

    private function runner(int $maxLines = 50): GameSlipRunner
    {
        return new GameSlipRunner(
            place: function (string $game, string $type, string $number, string $stake, int $draw, string $key): array {
                $this->placed[] = ['game' => $game, 'type' => $type, 'number' => $number, 'stake' => $stake, 'drawId' => $draw, 'key' => $key];

                return $this->receipt($number, $stake);
            },
            quote: $this->noQuote(),
            maxLines: $maxLines,
            currency: 'THB',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function receipt(string $number, string $stake, string $status = 'accepted'): array
    {
        return [
            'bet_id' => (int) $number,
            'game_code' => 'speed_88',
            'bet_type' => 'exact_4d',
            'number' => $number,
            'stake' => number_format((float) $stake, 2, '.', ''),
            'potential_payout' => bcmul($stake, '90', 2),
            'status' => $status,
        ];
    }

    private function noQuote(): Closure
    {
        return function (): array {
            $this->fail('A purchase must not price a line through the quote closure.');
        };
    }

    private function noPlace(): Closure
    {
        return function (): array {
            $this->fail('A quote must never buy a line.');
        };
    }
}
