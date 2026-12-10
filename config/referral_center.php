<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Referral & Affiliate Center pages
|--------------------------------------------------------------------------
|
| Only what the seven server-rendered pages need on top of the figures
| ReferralCenterService already owns. Nothing here changes a number:
|   - the active window, commission rate and masking rules live in
|     ReferralCenterService / config('rewards.referral.*');
|   - the payout minimum and maximum are the withdrawal rules in
|     config('finance.withdrawal.*'), because a payout request IS a withdrawal
|     request (POST /api/v1/me/referral-center/payout-requests).
|
*/

return [
    // View that hosts one referral page. It receives $referral (the page payload), $referralPage (the content
    // partial to include) and $pageTitle. The default is a plain standalone document: no site header, sidebar
    // or layout. To show the pages inside your own layout, point REFERRAL_CENTER_HOST_VIEW at a view of yours
    // that @includes $referralPage in its main area.
    'host_view' => env('REFERRAL_CENTER_HOST_VIEW', 'player.referral.host'),

    // Rows per page on the Active Users list.
    'per_page' => 10,

    // Referred members shown in the "Your Referral Team" card of the center page.
    'team_size' => 5,

    // Latest commissions listed on the Commission Overview page.
    'recent_commissions' => 6,
];
