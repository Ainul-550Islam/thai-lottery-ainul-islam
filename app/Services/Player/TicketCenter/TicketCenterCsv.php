<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

use Generator;

/**
 * CSV for the "Download Tickets" quick action: the ticket rows exactly as the list API sends them.
 *
 * - UTF-8 with a byte-order mark, so Excel reads the baht sign and Thai text correctly.
 * - Every cell is quoted, CRLF line ends (RFC 4180); line breaks inside a cell become a space.
 * - Spreadsheet formula injection is neutralised: a cell that starts with = + - @ TAB or CR gets a leading apostrophe.
 * - Money stays the decimal STRING the projector produced ("80.00"): no float, no rounding.
 *
 * No framework dependency: this class is unit-testable with plain PHP.
 */
final class TicketCenterCsv
{
    /** @var list<string> */
    public const HEADER = ['Ticket ID', 'Number', 'Game', 'Issuer', 'Draw', 'Purchased', 'Price', 'Prize', 'Currency', 'Status'];

    public static function bom(): string
    {
        return "\xEF\xBB\xBF";
    }

    /**
     * @param  array<string, mixed>  $row  one ticket row of TicketCenterState
     * @return list<string>
     */
    public static function cells(array $row): array
    {
        $out = [];

        foreach (['id', 'number', 'game', 'issuer', 'drawAt', 'purchasedAt', 'price', 'prize', 'currency', 'status'] as $key) {
            $v = $row[$key] ?? '';
            $out[] = is_scalar($v) ? (string) $v : '';
        }

        return $out;
    }

    /**
     * @param  list<string|int|float|null>  $cells
     */
    public static function line(array $cells): string
    {
        $quoted = [];

        foreach ($cells as $cell) {
            $s = (string) $cell;
            $s = (string) preg_replace('/\r\n|\r|\n/', ' ', $s);

            if ($s !== '' && strpbrk($s[0], "=+-@\t") !== false) {
                $s = "'".$s;
            }

            $quoted[] = '"'.str_replace('"', '""', $s).'"';
        }

        return implode(',', $quoted)."\r\n";
    }

    /**
     * The whole document, one chunk at a time (BOM + header first).
     *
     * @param  iterable<array<string, mixed>>  $rows
     * @return Generator<int, string>
     */
    public static function document(iterable $rows): Generator
    {
        yield self::bom().self::line(self::HEADER);

        foreach ($rows as $row) {
            yield self::line(self::cells($row));
        }
    }
}
