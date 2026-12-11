<?php

declare(strict_types=1);

namespace App\Services\PlaceBet\Boards;

use App\Services\Lottery\PcsoLotteryService;
use App\Services\LotteryGames\GameAvailabilityService;
use App\Services\LotteryGames\GameRegistry;
use App\Services\LotteryGames\GameResultIngestionService;
use App\Services\LotteryGames\UpcomingDrawsService;
use App\Services\PlaceBet\BettingWalletResolver;

/**
 * Place Bet board of PCSO 6D.
 *
 * WHAT IS REAL HERE, AND WHAT IS DELIBERATELY NOT
 * The PCSO lane of this platform is a RESULTS lane: it owns no tickets, no stakes and no payouts, and the
 * repository documents that it has no verified PCSO product-to-draw-to-selection-to-wallet purchase contract
 * (PcsoLotteryPurchaseCapabilityService publishes a disabled capability instead of inventing a price, a balance
 * rule or a ticket issuer). So this page does two things, both real:
 *
 *  1. it shows the latest PUBLISHED PCSO six-digit result in the "Last draw results" panel, read from the PCSO
 *     lane's own tables; and
 *  2. it is open for betting only if the digit-game lane itself declares a `pcso_6d` game and that game passes
 *     the nine gates, exactly like Speed 88 and Lao-Hanoi 4D. Until an operator defines that game with its
 *     official rules, the page is closed with the reason `pcso_purchase_not_available`.
 *
 * It never offers a price, an odds figure or a checkout of its own.
 */
final class Pcso6DBoard extends DigitGameBoard
{
    public function __construct(
        GameRegistry $registry,
        GameAvailabilityService $availability,
        UpcomingDrawsService $upcoming,
        GameResultIngestionService $results,
        BettingWalletResolver $wallets,
        private readonly PcsoLotteryService $pcso,
    ) {
        parent::__construct($registry, $availability, $upcoming, $results, $wallets);
    }

    protected function gameCode(): string
    {
        return 'pcso_6d';
    }

    protected function undeclaredReason(): string
    {
        return 'pcso_purchase_not_available';
    }

    /**
     * The latest published PCSO six-digit result. A draw whose six-digit category was "Off" has no value to show
     * and is skipped; it is never rendered as zeros.
     *
     * @return list<array{draw_number: string, first_prize: string|null, bottom_two: string|null, has_bottom_two: bool, published_at: string|null}>
     */
    protected function lastResults(): array
    {
        $result = $this->pcso->latestResult();
        $sixDigit = $result?->sixDigit();

        if ($result === null || $sixDigit === null) {
            return [];
        }

        $draw = $result->draw;

        return [[
            'draw_number' => (string) $draw->draw_reference,
            'first_prize' => $sixDigit,
            'bottom_two' => null,
            'has_bottom_two' => false,
            'published_at' => $draw->draw_date->format('d M Y'),
        ]];
    }
}
