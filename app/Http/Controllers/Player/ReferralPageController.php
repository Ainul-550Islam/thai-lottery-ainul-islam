<?php

declare(strict_types=1);

namespace App\Http\Controllers\Player;

use App\Http\Controllers\Controller;
use App\Services\Player\Shell\ShellViewData;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;

/**
 * The player's Referral Program page (sidebar key "referral"). A shell only: gold-referral.js loads
 * api.v1.me.referral-center.show, requests payouts through ...payout-requests.store and lists the member's
 * own bank accounts from api.v1.me.bank-accounts.index. The page never receives another member's data.
 */
final class ReferralPageController extends Controller
{
    public function __invoke(): View
    {
        $url = static fn (string $name): string => Route::has($name) ? route($name) : '';

        return view('player.referral.index', [
            'promo' => ShellViewData::promo(),
            'endpoint' => $url('api.v1.me.referral-center.show'),
            'payoutEndpoint' => $url('api.v1.me.referral-center.payout-requests.store'),
            'banksEndpoint' => $url('api.v1.me.bank-accounts.index'),
        ]);
    }
}
