<?php

declare(strict_types=1);

namespace Tests\Unit\DrawsResults;

use App\Services\DrawsResults\Support\RowFactory;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * What a player is shown for a stored result: digits stay strings, a missing value
 * stays missing, a time is the page-timezone time of the real draw.
 */
final class RowFactoryTest extends TestCase
{
    public function test_balls_keep_leading_zeros_and_reject_anything_that_is_not_a_digit_string(): void
    {
        $this->assertSame(['0', '4', '7', '3', '8', '2'], RowFactory::balls('047382'));
        $this->assertSame(['1', '2'], RowFactory::balls(' 12 '));
        $this->assertNull(RowFactory::balls('12a4'));
        $this->assertNull(RowFactory::balls(''));
        $this->assertNull(RowFactory::balls('   '));
        $this->assertNull(RowFactory::balls(null));
        $this->assertNull(RowFactory::balls(123), 'an integer has already lost its leading zeros: not a result');
        $this->assertNull(RowFactory::balls('١٢٣'), 'non-ASCII digits are not balls');
    }

    public function test_a_two_digit_number_is_exactly_two_digits(): void
    {
        $this->assertSame('82', RowFactory::twoDigit('82'));
        $this->assertSame('07', RowFactory::twoDigit(' 07 '));
        $this->assertNull(RowFactory::twoDigit('7'), 'never padded');
        $this->assertNull(RowFactory::twoDigit('123'), 'never cut');
        $this->assertNull(RowFactory::twoDigit(null));
        $this->assertNull(RowFactory::twoDigit(82));
    }

    public function test_an_amount_is_a_positive_decimal_string_or_nothing(): void
    {
        $this->assertSame('6000000.00', RowFactory::amount('6000000.00'));
        $this->assertSame('12.5', RowFactory::amount('12.5'));
        $this->assertSame('6000000', RowFactory::amount(6000000));
        $this->assertNull(RowFactory::amount('0.00'), 'an undeclared tier is unknown, not a prize of nothing');
        $this->assertNull(RowFactory::amount('0'));
        $this->assertNull(RowFactory::amount('-5'));
        $this->assertNull(RowFactory::amount('1e5'));
        $this->assertNull(RowFactory::amount('abc'));
        $this->assertNull(RowFactory::amount(''));
        $this->assertNull(RowFactory::amount(null));
        $this->assertNull(RowFactory::amount(12.5), 'a float has already been rounded by someone: refused');
    }

    public function test_the_glo_face_is_the_2d_when_recorded_and_the_first_prize_otherwise(): void
    {
        $this->assertSame(['label' => 'GLO L6 – 2D', 'balls' => ['8', '2']], RowFactory::gloFace('82', '047382'));
        $this->assertSame(['label' => 'GLO L6', 'balls' => ['0', '4', '7', '3', '8', '2']], RowFactory::gloFace(null, '047382'));
        $this->assertSame(['label' => 'GLO L6', 'balls' => ['0', '4', '7', '3', '8', '2']], RowFactory::gloFace('7', '047382'), 'a malformed 2D is not shown');
    }

    public function test_a_moment_is_shown_in_the_page_timezone_and_the_date_follows_it(): void
    {
        $bangkok = RowFactory::moment('2026-11-24T08:00:00+00:00', 'Asia/Bangkok');
        $this->assertSame('2026-11-24T15:00:00+07:00', $bangkok['at']);
        $this->assertSame('2026-11-24', $bangkok['date']);

        // 18:30 UTC on the 23rd is already 01:30 on the 24th in Bangkok.
        $rolled = RowFactory::moment('2026-11-23T18:30:00+00:00', 'Asia/Bangkok');
        $this->assertSame('2026-11-24T01:30:00+07:00', $rolled['at']);
        $this->assertSame('2026-11-24', $rolled['date']);

        $fromObject = RowFactory::moment(new DateTimeImmutable('2026-11-24T08:00:00+00:00'), 'Asia/Bangkok');
        $this->assertSame('2026-11-24T15:00:00+07:00', $fromObject['at']);
    }

    public function test_an_unreadable_moment_is_nothing_not_today(): void
    {
        $this->assertSame(['at' => null, 'date' => null], RowFactory::moment(null, 'Asia/Bangkok'));
        $this->assertSame(['at' => null, 'date' => null], RowFactory::moment('', 'Asia/Bangkok'));
        $this->assertSame(['at' => null, 'date' => null], RowFactory::moment('   ', 'Asia/Bangkok'));
        $this->assertSame(['at' => null, 'date' => null], RowFactory::moment('not a date', 'Asia/Bangkok'));
        $this->assertSame(['at' => null, 'date' => null], RowFactory::moment('2026-11-24T08:00:00+00:00', 'Nowhere/Land'));
    }

    public function test_a_local_draw_time_is_converted_from_the_draws_own_timezone(): void
    {
        // 21:00 in Manila (UTC+8) is 20:00 in Bangkok (UTC+7).
        $m = RowFactory::localMoment('2026-11-24', '21:00', 'Asia/Manila', 'Asia/Bangkok');
        $this->assertSame('2026-11-24T20:00:00+07:00', $m['at']);
        $this->assertSame('2026-11-24', $m['date']);

        // 00:30 in Manila is 23:30 the PREVIOUS day in Bangkok: the date follows the shown time.
        $early = RowFactory::localMoment('2026-11-24', '00:30', 'Asia/Manila', 'Asia/Bangkok');
        $this->assertSame('2026-11-23T23:30:00+07:00', $early['at']);
        $this->assertSame('2026-11-23', $early['date']);
    }

    public function test_a_date_without_a_usable_time_gives_the_date_only(): void
    {
        $this->assertSame(['at' => null, 'date' => '2026-11-24'], RowFactory::localMoment('2026-11-24', null, 'Asia/Manila', 'Asia/Bangkok'));
        $this->assertSame(['at' => null, 'date' => '2026-11-24'], RowFactory::localMoment('2026-11-24', '25:00', 'Asia/Manila', 'Asia/Bangkok'));
        $this->assertSame(['at' => null, 'date' => '2026-11-24'], RowFactory::localMoment('2026-11-24', '9:00', 'Asia/Manila', 'Asia/Bangkok'));
        $this->assertSame(['at' => null, 'date' => '2026-11-24'], RowFactory::localMoment('2026-11-24', '21:00', 'Nowhere/Land', 'Asia/Bangkok'));
    }

    public function test_an_impossible_date_is_nothing(): void
    {
        $this->assertSame(['at' => null, 'date' => null], RowFactory::localMoment('2026-02-30', '21:00', 'Asia/Manila', 'Asia/Bangkok'));
        $this->assertSame(['at' => null, 'date' => null], RowFactory::localMoment('24-11-2026', '21:00', 'Asia/Manila', 'Asia/Bangkok'));
        $this->assertSame(['at' => null, 'date' => null], RowFactory::localMoment(null, '21:00', 'Asia/Manila', 'Asia/Bangkok'));
    }

    public function test_a_fixture_source_is_a_sample(): void
    {
        $this->assertTrue(RowFactory::isSampleSource('fixture'));
        $this->assertTrue(RowFactory::isSampleSource('FixtureProvider'));
        $this->assertFalse(RowFactory::isSampleSource('official'));
        $this->assertFalse(RowFactory::isSampleSource(''));
        $this->assertFalse(RowFactory::isSampleSource(null));
    }

    public function test_only_published_imports_with_digits_count_and_the_newest_import_of_a_draw_wins(): void
    {
        $imports = [
            ['import_id' => 9, 'draw_no' => 'D-3', 'digits' => '11', 'status' => 'staged'],
            ['import_id' => 8, 'draw_no' => 'D-2', 'digits' => '22', 'status' => 'published'],
            ['import_id' => 7, 'draw_no' => 'D-2', 'digits' => '99', 'status' => 'published'],
            ['import_id' => 6, 'draw_no' => 'D-1', 'digits' => null, 'status' => 'published'],
            ['import_id' => 5, 'draw_no' => 'D-1', 'digits' => '33', 'status' => 'superseded'],
            ['import_id' => 4, 'draw_no' => '', 'digits' => '44', 'status' => 'published'],
            ['import_id' => 3, 'draw_no' => 'D-0', 'digits' => '00', 'status' => 'published'],
            ['import_id' => 2, 'draw_no' => 'D-X', 'digits' => '4x', 'status' => 'published'],
            ['import_id' => 1, 'draw_no' => 'D-Y', 'digits' => '55', 'status' => 'pruned'],
        ];

        $published = RowFactory::publishedByDraw($imports);

        $this->assertSame(['D-2', 'D-0'], array_map('strval', array_keys($published)));
        $this->assertSame('22', $published['D-2']['digits'], 'newest published import wins');
        $this->assertSame('00', $published['D-0']['digits'], 'a leading-zero result is a result');
    }

    public function test_newest_draw_first_with_unknown_times_last_and_ties_to_the_newer_import(): void
    {
        $sorted = RowFactory::sortNewestFirst([
            ['ts' => 0, 'importId' => 50, 'k' => 'unknown'],
            ['ts' => 1000, 'importId' => 1, 'k' => 'old'],
            ['ts' => 2000, 'importId' => 2, 'k' => 'tie-old-import'],
            ['ts' => 2000, 'importId' => 3, 'k' => 'tie-new-import'],
        ]);

        $this->assertSame(['tie-new-import', 'tie-old-import', 'old', 'unknown'], array_column($sorted, 'k'));
    }

    public function test_row_shapes_are_stable(): void
    {
        $moment = ['at' => '2026-11-24T15:00:00+07:00', 'date' => '2026-11-24'];

        $latest = RowFactory::latestRow('Speed 88', 'S-1', $moment, ['9', '2'], null, false);
        $this->assertSame(['label', 'drawNo', 'at', 'date', 'balls', 'url', 'sample'], array_keys($latest));

        $history = RowFactory::historyRow('S-1', $moment, ['9', '2'], null, null, true, [['label' => '2D', 'balls' => ['9', '2']]]);
        $this->assertSame(['drawNo', 'at', 'date', 'balls', 'extras', 'jackpot', 'url', 'sample', 'status'], array_keys($history));
        $this->assertSame('published', $history['status']);
        $this->assertNull($history['jackpot'], 'no jackpot stays null, never 0');
        $this->assertTrue($history['sample']);
    }
}
