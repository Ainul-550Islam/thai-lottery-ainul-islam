<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

/**
 * Pure projection: plain facts about one ticket -> the Ticket object that resources/js/gold-tickets.js
 * renders (see the TicketCenterState typedef at the top of that file).
 *
 * WHY THIS IS A SEPARATE, FRAMEWORK-FREE CLASS
 * Everything that decides what a player is told about their money lives here and nowhere else: the
 * status shown, the prize paid, the price, the numbers. PlayerTicketCenterService only reads rows and
 * hands the facts over, so this class can be tested with plain PHP and no database.
 *
 * MONEY
 * Every amount is an exact decimal string handled with bcmath. No float is ever used, summed or
 * rounded. The prize of a ticket is the sum of actual_payout over its bets that are won AND paid (the
 * definition in MyBetsQueryService::winningScope()); nothing is estimated from potential_payout.
 *
 * Nothing is invented: a value that is not in the facts is left out of the result (or null), never
 * defaulted to a plausible-looking number.
 */
final class TicketCenterProjector
{
    /** Tone of the game badge, keyed by BetType / DrawType value. */
    private const TONES = [
        '2d' => 'blue',
        '3d' => 'purple',
        'tod' => 'green',
        'run' => 'gold',
    ];

    /**
     * @param  array{
     *     ticket_number: string,
     *     status: string,
     *     total_amount: mixed,
     *     currency_symbol: string|null,
     *     purchased_at: string|null,
     *     draw: array{status: string|null, scheduled_at: string|null, type: string|null, type_label: string|null, game_name: string|null}|null,
     *     bets: list<array{type: string|null, type_label: string|null, status: string, actual_payout: mixed, items: list<array{number: string, position: string|null}>}>
     * }  $facts
     * @return array<string, mixed>
     */
    public static function ticket(array $facts, string $url, bool $withNumbers = false): array
    {
        $draw = $facts['draw'];
        $bets = $facts['bets'];

        $hasPaidWin = false;
        $paid = [];

        foreach ($bets as $bet) {
            if ($bet['status'] === 'won' && bccomp(self::dec($bet['actual_payout']), '0.00', 2) > 0) {
                $hasPaidWin = true;
                $paid[] = $bet['actual_payout'];
            }
        }

        $numbers = self::numbers($bets);
        $typeKey = $draw['type'] ?? ($bets[0]['type'] ?? null);

        $row = [
            'id' => $facts['ticket_number'],
            'number' => $numbers[0]['number'] ?? $facts['ticket_number'],
            'game' => $draw['game_name'] ?? $draw['type_label'] ?? ($bets[0]['type_label'] ?? ''),
        ];

        if ($typeKey !== null && isset(self::TONES[$typeKey])) {
            $row['tone'] = self::TONES[$typeKey];
        }

        $row['drawAt'] = $draw['scheduled_at'] ?? null;
        $row['purchasedAt'] = $facts['purchased_at'];
        $row['price'] = self::dec($facts['total_amount']);
        $row['prize'] = self::sumDecimal($paid);
        $row['status'] = TicketCenterStatus::resolve($facts['status'], $draw['status'] ?? null, $hasPaidWin);
        $row['url'] = $url;

        if ($facts['currency_symbol'] !== null && $facts['currency_symbol'] !== '') {
            $row['currency'] = $facts['currency_symbol'];
        }

        if ($withNumbers && $numbers !== []) {
            $row['numbers'] = $numbers;
        }

        return $row;
    }

    /**
     * Every selected number of the ticket, in bet order then item order, labelled with the bet's market.
     * The number is kept as a string so leading zeros ("007") survive.
     *
     * @param  list<array{type: string|null, type_label: string|null, status: string, actual_payout: mixed, items: list<array{number: string, position: string|null}>}>  $bets
     * @return list<array{market: string, number: string}>
     */
    public static function numbers(array $bets): array
    {
        $out = [];

        foreach ($bets as $bet) {
            $market = (string) ($bet['type_label'] ?? $bet['type'] ?? '');

            foreach ($bet['items'] as $item) {
                $label = $market;

                if ($item['position'] !== null && $item['position'] !== '') {
                    $label = $label === '' ? $item['position'] : $label.' · '.$item['position'];
                }

                $out[] = ['market' => $label, 'number' => (string) $item['number']];
            }
        }

        return $out;
    }

    /**
     * Normalise a database amount to an exact two-decimal string. Anything that is not a plain decimal
     * becomes '0.00' rather than throwing in the middle of a list render.
     */
    public static function dec(mixed $value): string
    {
        if (is_float($value)) {
            // Only reachable on drivers that hand back floats (SQLite in tests); MySQL returns strings.
            $value = sprintf('%.2f', $value);
        } elseif (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return '0.00';
        }

        $value = trim($value);

        if (preg_match('/^-?\d+(\.\d+)?$/', $value) !== 1) {
            return '0.00';
        }

        return bcadd($value, '0', 2);
    }

    /**
     * Exact sum of decimal amounts.
     *
     * @param  iterable<mixed>  $values
     */
    public static function sumDecimal(iterable $values): string
    {
        $sum = '0.00';

        foreach ($values as $value) {
            $sum = bcadd($sum, self::dec($value), 2);
        }

        return $sum;
    }

    /**
     * Percentage change between two counts, rounded to a whole percent.
     *
     * Null when there is nothing to compare against (previous = 0): a delta is never computed against
     * zero or an invented baseline, the same rule as config/player_experience.php.
     */
    public static function delta(int $current, int $previous): ?int
    {
        if ($previous <= 0) {
            return null;
        }

        return (int) round((($current - $previous) * 100) / $previous);
    }
}
