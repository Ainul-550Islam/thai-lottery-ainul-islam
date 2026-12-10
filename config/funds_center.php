<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Deposit & Withdrawal Center
|--------------------------------------------------------------------------
|
| Settings of App\Support\FundsCenter\LiveFundsCenterData - the data layer that connects the center to your real
| backend (deposits, withdrawals, bank accounts, balance, history, support).
|
| Everything money-related (limits, fees, processing hours, the receiving bank account, the PromptPay merchant,
| TrueMoney, slip verification ...) is read from YOUR existing config files and is not repeated here:
|
|   payment.deposit.*  payment.withdrawal.*  payment.gateways.*     finance.deposit.*  finance.withdrawal.*
|   slip_verification.*  truemoney.*  rewards.bank_accounts.*        site market / currency settings
|
| This file only decides which pages of the center are switched on and a few display details.
| A method that is not ready on the backend (gateway not configured, rail closed, no limits set ...) is hidden
| automatically - the center never shows a payment method it cannot complete.
|
*/
return [

    /*
    | Data layer
    |   live   - LiveFundsCenterData: the real backend (default)
    |   sample - FundsCenterData: the design sample; it saves nothing (for design review only)
    */
    'driver' => env('FUNDS_CENTER_DRIVER', 'live'),

    /*
    | Deposit methods (the keys are the ones the pages use)
    |   enabled - show the method when the backend is ready for it
    |   rail    - the backend rail behind it: bank_transfer | promptpay | truemoney_voucher | null (= none, always hidden)
    |
    |   speed, eta, eta_long   (optional) the texts of the method cards, e.g. 'Instant', '(1-5 min)', '1-5 minutes'.
    |                          They are display text only - set them to the service level you really give.
    |                          Left out = the design's texts.
    |
    | bank-transfer  the player transfers to your bank account and uploads the slip (slip verification)
    | promptpay      a one-time PromptPay QR per deposit, matched automatically; the slip is optional
    | truemoney      the player pastes a TrueMoney gift-voucher link, which is redeemed on the spot
    | qr-payment     a second name for the PromptPay rail - OFF by default so the player does not see it twice
    | crypto         the backend has no crypto rail - always hidden
    */
    'deposit_methods' => [
        'bank-transfer' => ['enabled' => true, 'rail' => 'bank_transfer'],
        'promptpay' => ['enabled' => true, 'rail' => 'promptpay'],
        'truemoney' => ['enabled' => true, 'rail' => 'truemoney_voucher'],
        'qr-payment' => ['enabled' => false, 'rail' => 'promptpay'],
        'crypto' => ['enabled' => false, 'rail' => null],
    ],

    /*
    | Withdrawal methods.  The backend pays bank transfers to a verified bank account of the player; the other
    | methods have no rail and stay hidden.
    */
    'withdraw_methods' => [
        'bank-transfer' => ['enabled' => true, 'rail' => 'bank_transfer'],
        'promptpay' => ['enabled' => false, 'rail' => null],
        'truemoney' => ['enabled' => false, 'rail' => null],
        'crypto' => ['enabled' => false, 'rail' => null],
    ],

    /*
    | Slip upload.  null / empty = use what the slip-verification provider really accepts.
    |   max_kb            largest slip image in KB (provider default: slipok 5120, others 3906)
    |   accept            the file input's accept attribute
    |   mimes             Laravel "mimes:" list used by the validation
    |   show_extra_fields show the "sent at" and "sender last 4 digits" boxes (the backend does not use them, so they are off)
    */
    'slip' => [
        'max_kb' => null,
        'accept' => 'image/jpeg,image/png',
        'mimes' => 'jpg,jpeg,png',
        'show_extra_fields' => false,
    ],

    /*
    | (Added.) How many times a player may confirm a deposit per hour: slip uploads and TrueMoney voucher links
    | (POST player/funds/deposit/payment).  "Proceed to Deposit" (how many deposits can be OPENED per hour) keeps the
    | 'deposit' limiter of the app (security.rate_limits.deposit.max_per_hour).  The two are counted separately so a
    | player whose first slip photo is rejected can try again within the slip's validity window instead of being locked
    | out after a few tries.  Every slip upload is a paid call to the slip provider, so keep this finite.
    */
    'deposit_proof_per_hour' => (int) env('FUNDS_CENTER_PROOF_PER_HOUR', 10),

    /*
    | Transaction History: how many of the newest deposits and withdrawals (each) the list is built from.
    | The totals at the top are always counted over ALL records; one transaction always opens by its reference.
    */
    'history' => [
        'window' => (int) env('FUNDS_CENTER_HISTORY_WINDOW', 500),
    ],

    /*
    | Re-use an open pending deposit when the player starts the same method and amount again (instead of creating
    | another pending row each time the page is opened).
    */
    'reuse_pending' => (bool) env('FUNDS_CENTER_REUSE_PENDING', true),

    /*
    | Show the account grade (Bronze, Silver ...) next to the player's name in the header.
    */
    'show_tier' => true,
];
