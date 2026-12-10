<?php

declare(strict_types=1);

namespace Tests\Unit\Player\TicketCenter;

use App\Services\Player\TicketCenter\TicketCenterCsv;
use PHPUnit\Framework\TestCase;

final class TicketCenterCsvTest extends TestCase
{
    /** @return array<string, mixed> */
    private function row(array $over = []): array
    {
        return array_merge([
            'id' => 'TL20251108001', 'number' => '123456', 'game' => 'GLO L6', 'drawAt' => '2025-11-16T22:00:00+07:00',
            'purchasedAt' => '2025-11-08T21:45:00+07:00', 'price' => '80.00', 'prize' => '12000.00', 'currency' => '฿',
            'status' => 'winning', 'url' => '/tickets/TL20251108001', 'qr' => '{"v":1}', 'downloadUrl' => '/x',
        ], $over);
    }

    public function test_the_document_starts_with_a_bom_and_the_header_and_has_one_line_per_row(): void
    {
        $chunks = iterator_to_array(TicketCenterCsv::document([$this->row(), $this->row(['id' => 'TL2'])]), false);

        $this->assertCount(3, $chunks);
        $this->assertStringStartsWith("\xEF\xBB\xBF\"Ticket ID\",\"Number\",\"Game\",\"Issuer\",\"Draw\",\"Purchased\",\"Price\",\"Prize\",\"Currency\",\"Status\"\r\n", $chunks[0]);
        $this->assertSame('"TL20251108001","123456","GLO L6","","2025-11-16T22:00:00+07:00","2025-11-08T21:45:00+07:00","80.00","12000.00","฿","winning"'."\r\n", $chunks[1]);
    }

    public function test_an_empty_list_is_just_the_header(): void
    {
        $this->assertSame(["\xEF\xBB\xBF".TicketCenterCsv::line(TicketCenterCsv::HEADER)], iterator_to_array(TicketCenterCsv::document([]), false));
    }

    public function test_only_the_exported_columns_leave_the_server(): void
    {
        $cells = TicketCenterCsv::cells($this->row());

        $this->assertCount(count(TicketCenterCsv::HEADER), $cells);
        $this->assertStringNotContainsString('qr', implode('|', $cells));
        $this->assertStringNotContainsString('/x', implode('|', $cells));
    }

    public function test_money_stays_the_decimal_string_it_was(): void
    {
        $cells = TicketCenterCsv::cells($this->row(['price' => '80.10', 'prize' => '0.00']));

        $this->assertSame('80.10', $cells[6]);
        $this->assertSame('0.00', $cells[7]);
    }

    public function test_formula_injection_is_neutralised(): void
    {
        $line = TicketCenterCsv::line(['=1+1', '+1', '-1', '@SUM(A1)', "\tx", '=cmd|\' /C calc\'!A0', 'TL2025', '80.00']);

        $this->assertSame('"\'=1+1","\'+1","\'-1","\'@SUM(A1)","\'	x","\'=cmd|\' /C calc\'!A0","TL2025","80.00"'."\r\n", $line);
    }

    public function test_quotes_commas_and_line_breaks_cannot_break_a_row(): void
    {
        $line = TicketCenterCsv::line(['a"b', 'c,d', "e\r\nf", "g\nh", '']);

        $this->assertSame('"a""b","c,d","e f","g h",""'."\r\n", $line);
        $this->assertSame(['a"b', 'c,d', 'e f', 'g h', ''], str_getcsv(rtrim($line, "\r\n"), ',', '"', ''));
    }

    public function test_null_numbers_and_non_scalars_become_plain_text(): void
    {
        $this->assertSame('"","7","1.5"'."\r\n", TicketCenterCsv::line([null, 7, 1.5]));

        $cells = TicketCenterCsv::cells($this->row(['game' => ['x'], 'issuer' => null, 'number' => 42]));

        $this->assertSame('', $cells[2]);
        $this->assertSame('', $cells[3]);
        $this->assertSame('42', $cells[1]);
    }

    public function test_a_round_trip_through_a_csv_parser_gives_the_same_cells_and_keeps_unicode(): void
    {
        $row = $this->row(['game' => 'สลากกินแบ่ง', 'issuer' => 'GLO']);
        $doc = implode('', iterator_to_array(TicketCenterCsv::document([$row]), false));
        $lines = explode("\r\n", rtrim(substr($doc, 3), "\r\n"));

        $this->assertSame(TicketCenterCsv::HEADER, str_getcsv($lines[0], ',', '"', ''));
        $this->assertSame(TicketCenterCsv::cells($row), str_getcsv($lines[1], ',', '"', ''));
        $this->assertTrue(mb_check_encoding($doc, 'UTF-8'));
        $this->assertStringContainsString('฿', $doc);
    }
}
