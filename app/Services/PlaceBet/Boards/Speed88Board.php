<?php

declare(strict_types=1);

namespace App\Services\PlaceBet\Boards;

/**
 * Place Bet board of Speed 88 (lane game `speed_88`).
 */
final class Speed88Board extends DigitGameBoard
{
    protected function gameCode(): string
    {
        return 'speed_88';
    }
}
