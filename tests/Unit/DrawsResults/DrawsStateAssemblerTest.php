<?php

declare(strict_types=1);

namespace Tests\Unit\DrawsResults;

use App\Services\DrawsResults\DrawsStateAssembler;
use App\Services\DrawsResults\LotterySnapshot;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The rules that decide what the Draws & Results page tells a player.
 *
 * Plain PHPUnit, no Laravel and no database: DrawsStateAssembler is pure on
 * purpose, so these run in milliseconds and cannot be broken by a migration.
 */
final class DrawsStateAssemblerTest extends TestCase
{
    private const NOW = '2026-11-23T10:00:00+07:00';
    private const TZ = 'Asia/Bangkok';

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }

    private function row(string $drawNo, array $extra = []): array
    {
        return $extra + [
            'label' => 'X',
            'drawNo' => $drawNo,
            'at' => '2026-11-16T15:00:00+07:00',
            'date' => '2026-11-16',
            'balls' => ['1', '2'],
            'url' => null,
            'sample' => false,
        ];
    }

    public function test_a_missing_lottery_is_unavailable_and_an_empty_one_is_empty(): void
    {
        $state = (new DrawsStateAssembler())->assemble(
            ['glo' => new LotterySnapshot('glo'), 's88' => $this->snapshotWithResult('s88')],
            null,
            $this->now(),
            self::TZ,
        );

        $this->assertSame('empty', $state['sources']['glo']);
        $this->assertSame('ok', $state['sources']['s88']);
        $this->assertSame('unavailable', $state['sources']['lao'], 'a lottery that was not supplied is unavailable');
        $this->assertSame('unavailable', $state['sources']['pcso']);
    }

    public function test_a_lane_that_could_not_be_read_is_unavailable_not_empty(): void
    {
        $state = (new DrawsStateAssembler())->assemble(
            ['glo' => LotterySnapshot::unavailable('glo')],
            null,
            $this->now(),
            self::TZ,
        );

        $this->assertSame('unavailable', $state['sources']['glo']);
        $this->assertSame([], $state['history']['glo']);
    }

    public function test_nearest_is_the_soonest_future_draw_and_ignores_draws_already_past(): void
    {
        $state = (new DrawsStateAssembler())->assemble([
            'glo' => new LotterySnapshot('glo', next: ['drawNo' => 'G', 'drawAt' => '2026-12-01T15:00:00+07:00']),
            's88' => new LotterySnapshot('s88', next: ['drawNo' => 'S', 'drawAt' => '2026-11-23T10:15:00+07:00']),
            'lao' => new LotterySnapshot('lao', next: ['drawNo' => 'L', 'drawAt' => '2026-11-23T09:59:00+07:00']),
        ], null, $this->now(), self::TZ);

        $this->assertSame('s88', $state['nearest'], 'Lao is already past, Speed 88 is the soonest future draw');
        $this->assertSame('S', $state['upcoming']['s88']['drawNo']);
        $this->assertNull($state['upcoming']['pcso'], 'PCSO has no schedule and none is invented');
    }

    public function test_nearest_is_null_when_nothing_is_scheduled(): void
    {
        $state = (new DrawsStateAssembler())->assemble([], null, $this->now(), self::TZ);

        $this->assertNull($state['nearest']);
        $this->assertNull($state['live']);
    }

    public function test_live_is_glo_bound_and_carries_the_stream_url_it_was_given(): void
    {
        $state = (new DrawsStateAssembler())->assemble([
            'glo' => new LotterySnapshot('glo', next: ['drawNo' => 'G-1', 'drawAt' => '2026-12-01T15:00:00+07:00']),
        ], 'https://www.youtube.com/embed/abc123', $this->now(), self::TZ);

        $this->assertSame('glo', $state['live']['lottery']);
        $this->assertSame('GLO L6', $state['live']['title']);
        $this->assertSame('G-1', $state['live']['drawNo']);
        $this->assertSame('https://www.youtube.com/embed/abc123', $state['live']['streamUrl']);
    }

    public function test_a_configured_stream_is_kept_even_when_no_glo_draw_is_scheduled(): void
    {
        $state = (new DrawsStateAssembler())->assemble([], 'https://www.youtube.com/embed/abc123', $this->now(), self::TZ);

        $this->assertNotNull($state['live']);
        $this->assertNull($state['live']['drawNo']);
        $this->assertNull($state['live']['drawAt']);
        $this->assertSame('https://www.youtube.com/embed/abc123', $state['live']['streamUrl']);
    }

    public function test_latest_is_grouped_in_display_order_and_capped_per_lottery(): void
    {
        $rows = static fn (string $prefix, int $n): array => array_map(
            fn (int $i): array => ['label' => $prefix, 'drawNo' => "$prefix-$i", 'balls' => ['1']],
            range(1, $n),
        );

        $state = (new DrawsStateAssembler(latestPerLottery: 2))->assemble([
            'pcso' => new LotterySnapshot('pcso', latest: $rows('P', 5)),
            'glo' => new LotterySnapshot('glo', latest: $rows('G', 5)),
        ], null, $this->now(), self::TZ);

        $this->assertSame(['G-1', 'G-2', 'P-1', 'P-2'], array_column($state['latest'], 'drawNo'));
        $this->assertSame(['glo', 'glo', 'pcso', 'pcso'], array_column($state['latest'], 'lottery'));
    }

    public function test_a_row_cannot_claim_another_lotterys_tab(): void
    {
        $state = (new DrawsStateAssembler())->assemble([
            'glo' => new LotterySnapshot('glo', latest: [['lottery' => 'pcso', 'drawNo' => 'G-1', 'balls' => ['1']]]),
        ], null, $this->now(), self::TZ);

        $this->assertSame('glo', $state['latest'][0]['lottery']);
    }

    public function test_history_is_capped_and_keeps_leading_zeros_as_strings(): void
    {
        $history = array_map(
            static fn (int $i): array => ['drawNo' => "H-$i", 'balls' => ['0', '0', '4', '2', '0', '7'], 'jackpot' => null],
            range(1, 12),
        );

        $state = (new DrawsStateAssembler(historyPerLottery: 3))->assemble([
            'glo' => new LotterySnapshot('glo', history: $history),
        ], null, $this->now(), self::TZ);

        $this->assertCount(3, $state['history']['glo']);
        $this->assertSame(['0', '0', '4', '2', '0', '7'], $state['history']['glo'][0]['balls']);
        $this->assertNull($state['history']['glo'][0]['jackpot'], 'no jackpot stays null, never 0');
    }

    public function test_sample_is_true_when_any_shown_row_is_sample_and_false_otherwise(): void
    {
        $clean = (new DrawsStateAssembler())->assemble([
            'glo' => new LotterySnapshot('glo', latest: [$this->row('G-1')], history: [$this->row('G-1')]),
        ], null, $this->now(), self::TZ);
        $this->assertFalse($clean['sample']);

        $dirty = (new DrawsStateAssembler())->assemble([
            'glo' => new LotterySnapshot('glo', latest: [$this->row('G-1')], history: [$this->row('G-2', ['sample' => true])]),
        ], null, $this->now(), self::TZ);
        $this->assertTrue($dirty['sample']);
    }

    public function test_draw_dates_are_validated_deduplicated_sorted_and_split_per_lottery(): void
    {
        $state = (new DrawsStateAssembler())->assemble([
            'glo' => new LotterySnapshot('glo', dates: ['2026-11-16', '2026-11-01', '2026-11-16', 'not-a-date', '']),
            's88' => new LotterySnapshot('s88', dates: ['2026-11-16', '2026-11-20']),
        ], null, $this->now(), self::TZ);

        $this->assertSame(['2026-11-01', '2026-11-16'], $state['drawDatesBy']['glo']);
        $this->assertSame(['2026-11-16', '2026-11-20'], $state['drawDatesBy']['s88']);
        $this->assertSame(['2026-11-01', '2026-11-16', '2026-11-20'], $state['drawDates']);
        $this->assertSame([], $state['drawDatesBy']['pcso']);
    }

    public function test_a_next_draw_without_a_time_is_not_an_upcoming_draw(): void
    {
        $state = (new DrawsStateAssembler())->assemble([
            'glo' => new LotterySnapshot('glo', next: ['drawNo' => 'G-1', 'drawAt' => null]),
        ], null, $this->now(), self::TZ);

        $this->assertNull($state['upcoming']['glo']);
        $this->assertNull($state['nearest']);
    }

    public function test_the_state_reports_its_timezone_and_generation_time(): void
    {
        $state = (new DrawsStateAssembler())->assemble([], null, $this->now(), self::TZ);

        $this->assertSame(self::TZ, $state['timezone']);
        $this->assertSame(self::NOW, $state['generatedAt']);
    }

    private function snapshotWithResult(string $key): LotterySnapshot
    {
        return new LotterySnapshot($key, latest: [$this->row($key.'-1')], history: [$this->row($key.'-1')]);
    }
}
