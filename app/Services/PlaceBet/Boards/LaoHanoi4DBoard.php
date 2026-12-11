<?php

declare(strict_types=1);

namespace App\Services\PlaceBet\Boards;

/**
 * Place Bet board of Lao-Hanoi 4D (lane game `lao_hanoi_4d`).
 */
final class LaoHanoi4DBoard extends DigitGameBoard
{
    protected function gameCode(): string
    {
        return 'lao_hanoi_4d';
    }
}
