<?php

declare(strict_types=1);

namespace App\Services\PlaceBet;

use App\Enums\Currency;
use App\Exceptions\BetPurchaseException;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Betting\BetAmountService;
use App\Services\Betting\BetPurchaseWalletService;

/**
 * The wallet and currency a Place Bet page shows as spendable, resolved exactly as the GLO L6 page
 * (PlayerWebController::betSlip) resolves them: through the SAME two services the purchase itself uses, so the
 * page never presents a different wallet or currency as spendable than the one a bet would be charged to.
 *
 * It is advisory. The real purchase locks and re-checks the wallet, including its type, before any debit.
 * A player with no usable betting wallet gets a null wallet (the page then shows "not configured" in place of a
 * balance); that is a normal state to display, not an error, and it is the only exception handled here.
 */
final class BettingWalletResolver
{
    public function __construct(
        private readonly BetAmountService $amounts,
        private readonly BetPurchaseWalletService $wallets,
    ) {}

    /**
     * @return array{currency: Currency, wallet: Wallet|null}
     */
    public function forUser(User $user): array
    {
        $currency = $this->amounts->currency();

        try {
            $wallet = $this->wallets->resolveWallet($user, $currency);
            $this->wallets->assertBettingWallet($wallet);
        } catch (BetPurchaseException) {
            $wallet = null;
        }

        return ['currency' => $currency, 'wallet' => $wallet];
    }
}
