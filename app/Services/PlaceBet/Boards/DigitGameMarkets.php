<?php

declare(strict_types=1);

namespace App\Services\PlaceBet\Boards;

use App\DTOs\LotteryGames\GameDefinition;
use App\Enums\GameMatchMode;

/**
 * The game types a Place Bet page offers for a digit game, read from the game's own rule block.
 *
 * Nothing here is a rule. A bet type is offered only when the operator has configured BOTH its selection width
 * and its payout multiplier; a bet type still holding REQUIRED_INPUT (which the definition reports as null) is
 * left out, because a market without a configured multiplier could only be shown with an invented payout.
 *
 * THE LABEL IS PRESENTATION
 * "<digits>D" is the label of the design (2D, 3D, 4D). When several bet types of one game share a width (an
 * exact market and an any-order market on three digits, say) the width alone would give two identical pills,
 * so the match mode is added to tell them apart: "3D Exact", "3D Any Order". The market key stays the bet
 * type key, which is also what the slip posts and what the page URL is built from.
 */
final class DigitGameMarkets
{
    /**
     * @return array<string, array{label: string, digits: int, multiplier: string}>
     */
    public static function options(GameDefinition $definition): array
    {
        $rows = [];

        foreach ($definition->betTypeKeys() as $betType) {
            $digits = $definition->selectionDigitsFor($betType);
            $multiplier = $definition->payoutMultiplierFor($betType);

            if ($digits === null || $digits < 1 || $multiplier === null || trim($multiplier) === '') {
                continue;
            }

            $rows[] = [
                'key' => $betType,
                'digits' => $digits,
                'multiplier' => $multiplier,
                'mode' => $definition->matchModeFor($betType),
            ];
        }

        $perWidth = array_count_values(array_column($rows, 'digits'));
        $options = [];

        foreach ($rows as $row) {
            $label = $row['digits'].'D';

            if ($perWidth[$row['digits']] > 1 && $row['mode'] instanceof GameMatchMode) {
                $label .= ' '.self::modeName($row['mode']);
            }

            $options[$row['key']] = [
                'label' => $label,
                'digits' => $row['digits'],
                'multiplier' => $row['multiplier'],
            ];
        }

        return $options;
    }

    private static function modeName(GameMatchMode $mode): string
    {
        return match ($mode) {
            GameMatchMode::Exact => 'Exact',
            GameMatchMode::AnyOrder => 'Any Order',
            GameMatchMode::Prefix => 'Prefix',
            GameMatchMode::Suffix => 'Suffix',
        };
    }
}
