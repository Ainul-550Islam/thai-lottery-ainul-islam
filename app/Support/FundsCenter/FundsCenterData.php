<?php

declare(strict_types=1);

namespace App\Support\FundsCenter;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\UploadedFile;

/**
 * Data layer of the Deposit & Withdrawal Center - the ONE place where your real API plugs in.
 *
 * How it is organised
 * -------------------
 *   1. SOURCES  (section 1)  - small methods that return the raw records: the player, the balance, the deposit /
 *                              withdrawal methods, the saved bank accounts, the transactions, the information texts,
 *                              the support channels.  They return SAMPLE DATA that matches the reference design.
 *                              Replace the body of each one with a call to your API (or your database) and keep the
 *                              array keys - nothing else has to change.
 *   2. PAGES    (section 2)  - build exactly what each Blade view needs from the sources (the hub state, the amount
 *                              page, the payment page ...).  You normally never touch these.
 *   3. WRITES   (section 3)  - createDeposit / createWithdrawal / saveBankAccount / sendSupportMessage.  In this
 *                              sample version they do NOT save anything; they only return the result array the
 *                              controller expects.  Put your real API calls here.
 *
 * Amounts are plain numbers (never strings with a symbol); the views format them with FundsView::money().
 * Dates are ISO-8601 strings; the views show them in the page time zone.
 *
 * LIVE MODE (added): this class is no longer final.  LiveFundsCenterData extends it and replaces every source and
 * every write with the real Laravel backend (deposits, withdrawals, bank accounts, balance, history, support).  This
 * sample class is kept untouched as the fallback / design reference: set FUNDS_CENTER_DRIVER=sample to use it.
 * Everything that was private is now protected so the live subclass can reuse the same page builders.
 */
class FundsCenterData
{
    public const TZ = 'Asia/Bangkok';
    public const TZ_LABEL = 'ICT';
    public const CURRENCY = ['code' => 'THB', 'symbol' => '฿'];

    /** Slip uploads: the same limits are used by the controller validation and by the upload box. */
    public const SLIP_MAX_MB = 5;
    public const SLIP_ACCEPT = 'image/jpeg,image/png,image/webp,application/pdf';

    /** Rows per page on the Transaction History page. */
    public const HISTORY_PER_PAGE = 10;

    /** Minutes a payment page stays valid (countdown on Payment Details). */
    public const PAYMENT_MINUTES = 15;

    protected const STATUS_LABEL = [
        'completed' => 'Completed', 'pending' => 'Pending', 'processing' => 'Processing',
        'failed' => 'Failed', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled',
    ];

    /* ====================================================================================================
     * 0. SLIP LIMITS  -  one place for the controller validation and for the upload box (added for live mode)
     * ==================================================================================================== */

    /**
     * Largest slip image in KB (the unit of Laravel's "max:" rule).
     * Order: config('funds_center.slip.max_kb') -> the limit the slip-verification provider really accepts
     * (slipok 5 MiB, every other provider 4,000,000 bytes = 3906 KB) -> the sample constant.
     */
    public static function slipMaxKb(): int
    {
        $configured = function_exists('config') ? config('funds_center.slip.max_kb') : null;
        if (is_numeric($configured) && (int) $configured > 0) {
            return (int) $configured;
        }
        $provider = function_exists('config') ? strtolower((string) config('slip_verification.provider', '')) : '';
        if ($provider === 'slipok') {
            return 5 * 1024;
        }
        if ($provider !== '') {
            return (int) floor(4000000 / 1024);
        }

        return self::SLIP_MAX_MB * 1024;
    }

    /** The same limit in MB, as shown to the player (never rounded up, so the page never promises more than is accepted). */
    public static function slipMaxMb(): float
    {
        return floor(self::slipMaxKb() / 1024 * 10) / 10;
    }

    /** Value of the file input's accept attribute. */
    public static function slipAccept(): string
    {
        $configured = function_exists('config') ? config('funds_center.slip.accept') : null;

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::SLIP_ACCEPT;
    }

    /** Laravel "mimes:" list that matches slipAccept() (jpg,jpeg,png ...), used by the controller validation. */
    public static function slipMimes(): string
    {
        $configured = function_exists('config') ? config('funds_center.slip.mimes') : null;

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : 'jpg,jpeg,png,webp,pdf';
    }

    /**
     * Does the player have to type a withdrawal PIN?  The sample asks for one; the live backend has no PIN concept
     * (see config/funds_center.php -> withdraw.require_pin).
     */
    public function requiresWithdrawalPin(): bool
    {
        return true;
    }

    /**
     * Does this deposit method first create a real deposit record (so the payment page works from ?ref=...)?
     * The sample never does; the live class returns true for bank-transfer and promptpay.
     */
    public function startsStoredDeposit(string $method): bool
    {
        return false;
    }

    /**
     * Why depositPayment() returned null although the method exists (live mode: the provider response could not be
     * recovered, the rail is closed ...).  Plain text for the player, or null for a normal "not found".
     */
    public function paymentError(): ?string
    {
        return null;
    }

    /**
     * State of an existing deposit by its reference, for the payment page guard (live mode).
     * Returns null when the reference is unknown / belongs to somebody else; the sample knows no stored deposits.
     *
     * @return array{id:string,status:string}|null  status = pending|processing|completed|rejected|failed|cancelled
     */
    public function openDepositState(string $reference): ?array
    {
        return null;
    }

    /**
     * Creates (or re-opens) the deposit behind a payment page.  Called by POST player.funds.deposit.start.
     * The sample creates nothing, so no reference is returned and the controller falls back to the old
     * ?method=&amount= payment page.
     *
     * @return array{ok:bool,reference:?string,message:string}
     */
    public function startDeposit(string $method, float $amount, ?string $nonce = null): array
    {
        return ['ok' => true, 'reference' => null, 'message' => ''];
    }

    /* ====================================================================================================
     * 1. SOURCES  -  replace the bodies with your API
     * ==================================================================================================== */

    /** @return array{name:string,initials:string,tier:string,notifications:int,avatar:?string} */
    protected function user(): array
    {
        $u = function_exists('auth') ? auth()->user() : null;
        $name = trim((string) ($u->name ?? '')) !== '' ? trim((string) $u->name) : 'Ainul Islam';
        $parts = preg_split('/\s+/', $name) ?: [$name];
        $initials = mb_strtoupper(mb_substr($parts[0], 0, 1) . (isset($parts[1]) ? mb_substr($parts[1], 0, 1) : ''));

        return ['name' => $name, 'initials' => $initials, 'tier' => 'VIP Gold', 'notifications' => 3, 'avatar' => null];
    }

    /** @return array{available:float,pending_withdrawals:float,daily_limit:float,daily_used:float} */
    protected function balance(): array
    {
        return ['available' => 12450.00, 'pending_withdrawals' => 2000.00, 'daily_limit' => 200000.00, 'daily_used' => 5000.00];
    }

    /**
     * Deposit methods.  Keys: key,label,icon,select_icon,speed,eta,eta_long,min,max,fee_pct,fee_flat,fee_label,
     * tagline,proof(slip|txid|optional),steps[{t,d}],tips[],faq[{q,a}],badge?
     *
     * @return array<int, array<string, mixed>>
     */
    protected function depositMethodsSource(): array
    {
        return [
            [
                'key' => 'bank-transfer', 'label' => 'Bank Transfer', 'icon' => 'm-bank.png', 'select_icon' => 'sel-bank.png',
                'speed' => 'Instant', 'eta' => '(1-5 min)', 'eta_long' => '1–5 minutes',
                'min' => 100, 'max' => 500000, 'fee_pct' => 0, 'fee_flat' => 0, 'fee_label' => 'No fee', 'proof' => 'slip',
                'tagline' => 'Transfer from any Thai bank app, ATM or internet banking, then upload your slip.',
                'steps' => [
                    ['t' => 'Choose your amount', 'd' => 'Pick a quick amount or type your own. The minimum deposit is ฿100.'],
                    ['t' => 'Transfer to our account', 'd' => 'Use the bank details shown on the payment page and transfer the exact amount.'],
                    ['t' => 'Upload your slip', 'd' => 'Attach the transfer slip so it can be verified automatically.'],
                    ['t' => 'Balance updated', 'd' => 'Your balance is credited as soon as the transfer is verified.'],
                ],
                'tips' => [
                    'Transfer from a bank account in your own name - transfers from other names cannot be matched.',
                    'Transfer the exact amount shown, including the satang, so it can be matched automatically.',
                    'Keep your slip until the deposit shows as Completed in your history.',
                ],
                'faq' => [
                    ['q' => 'How long does a bank transfer take?', 'a' => 'Most transfers are verified within 1–5 minutes after you upload the slip. Outside bank service hours it can take a little longer.'],
                    ['q' => 'Can I transfer from a different person’s account?', 'a' => 'No. The sender name must match the name on your player account, otherwise the deposit is held for manual review.'],
                    ['q' => 'I transferred but my balance has not changed.', 'a' => 'Check Transaction History for the status. If it still says Pending after 15 minutes, contact 24/7 Support with your slip.'],
                ],
            ],
            [
                'key' => 'promptpay', 'label' => 'PromptPay', 'icon' => 'm-promptpay.png', 'select_icon' => 'm-promptpay.png',
                'speed' => 'Instant', 'eta' => '(1-5 min)', 'eta_long' => '1–5 minutes',
                'min' => 100, 'max' => 100000, 'fee_pct' => 0, 'fee_flat' => 0, 'fee_label' => 'No fee', 'proof' => 'slip',
                'tagline' => 'Pay with the PromptPay ID or QR from any Thai banking app.',
                'steps' => [
                    ['t' => 'Choose your amount', 'd' => 'Pick a quick amount or type your own. The minimum deposit is ฿100.'],
                    ['t' => 'Pay with PromptPay', 'd' => 'Scan the QR code or enter the PromptPay ID shown on the payment page.'],
                    ['t' => 'Confirm in your banking app', 'd' => 'Check the amount and the account name, then confirm the transfer.'],
                    ['t' => 'Balance updated', 'd' => 'Upload the slip and your balance is credited once it is verified.'],
                ],
                'tips' => [
                    'Make sure the account name in your banking app shows the company name before you confirm.',
                    'Each PromptPay transfer is limited by your own bank - split large deposits if your bank rejects the amount.',
                    'Do not reuse an old QR code; always use the one shown on the payment page.',
                ],
                'faq' => [
                    ['q' => 'What is the maximum PromptPay deposit?', 'a' => 'You can deposit up to ฿100,000 per transaction. Your own bank may apply a lower daily limit.'],
                    ['q' => 'Do I have to upload a slip?', 'a' => 'Yes, the slip lets us match your payment quickly. Without it the deposit has to be checked manually.'],
                ],
            ],
            [
                'key' => 'truemoney', 'label' => 'TrueMoney', 'icon' => 'm-truemoney.png', 'select_icon' => 'm-truemoney.png',
                'speed' => 'Instant', 'eta' => '(1-5 min)', 'eta_long' => '1–5 minutes',
                'min' => 100, 'max' => 50000, 'fee_pct' => 0, 'fee_flat' => 0, 'fee_label' => 'No fee', 'proof' => 'slip',
                'tagline' => 'Send from your TrueMoney Wallet to our wallet number.',
                'steps' => [
                    ['t' => 'Choose your amount', 'd' => 'Pick a quick amount or type your own. The minimum deposit is ฿100.'],
                    ['t' => 'Open TrueMoney Wallet', 'd' => 'Go to Transfer, then Transfer to Wallet, and enter our wallet number.'],
                    ['t' => 'Send the exact amount', 'd' => 'Confirm the amount and the wallet name before you send.'],
                    ['t' => 'Upload your slip', 'd' => 'Attach the transfer confirmation and wait for it to be verified.'],
                ],
                'tips' => [
                    'Your TrueMoney Wallet must be registered in your own name.',
                    'Wallet transfers are limited by your wallet level (Basic / Verified); check your limit first.',
                    'Screenshot the confirmation page - it is the slip you upload on the next step.',
                ],
                'faq' => [
                    ['q' => 'Is there a fee for TrueMoney deposits?', 'a' => 'We do not charge a fee. TrueMoney may charge its own fee depending on your wallet type.'],
                    ['q' => 'Which wallet number do I use?', 'a' => 'The number is shown on the payment page for every deposit; it can change, so never save it for later.'],
                ],
            ],
            [
                'key' => 'crypto', 'label' => 'Crypto', 'icon' => 'm-bitcoin.png', 'select_icon' => 'm-bitcoin.png',
                'speed' => 'Instant', 'eta' => '(1-10 min)', 'eta_long' => '1–10 minutes',
                'min' => 500, 'max' => 1000000, 'fee_pct' => 0, 'fee_flat' => 0, 'fee_label' => 'Network fee paid by sender', 'proof' => 'txid',
                'tagline' => 'Deposit USDT, BTC or ETH. Your balance is credited at the live THB rate.',
                'steps' => [
                    ['t' => 'Choose your amount', 'd' => 'Enter the amount in THB. The coin amount is calculated at the live rate.'],
                    ['t' => 'Pick coin and network', 'd' => 'Select the coin and the network you will send on - they must match your wallet.'],
                    ['t' => 'Send to our address', 'd' => 'Copy the deposit address and send the exact coin amount from your wallet.'],
                    ['t' => 'Wait for confirmations', 'd' => 'Your balance is credited after the required number of network confirmations.'],
                ],
                'tips' => [
                    'Always check that the network (TRC20, ERC20, BEP20 ...) is the same on both sides - a wrong network can lose your funds.',
                    'Send only the coin shown for the address. Other coins sent to it cannot be recovered.',
                    'The THB value is fixed at the rate when the deposit is confirmed on the network.',
                ],
                'faq' => [
                    ['q' => 'How many confirmations are needed?', 'a' => 'It depends on the network (for example 20 on TRC20, 12 on ERC20). The deposit page shows the number for the network you choose.'],
                    ['q' => 'I sent the wrong coin or network.', 'a' => 'Contact 24/7 Support immediately with the transaction hash. Recovery is not guaranteed.'],
                ],
            ],
            [
                'key' => 'qr-payment', 'label' => 'QR Payment', 'icon' => 'm-qr.png', 'select_icon' => 'm-qr.png',
                'speed' => 'Instant', 'eta' => '(1-5 min)', 'eta_long' => '1–5 minutes',
                'min' => 100, 'max' => 100000, 'fee_pct' => 0, 'fee_flat' => 0, 'fee_label' => 'No fee', 'proof' => 'optional',
                'tagline' => 'Scan a one-time QR code with any Thai banking app - credited automatically.',
                'steps' => [
                    ['t' => 'Choose your amount', 'd' => 'Pick a quick amount or type your own. The minimum deposit is ฿100.'],
                    ['t' => 'Scan the QR code', 'd' => 'Open your banking app, choose Scan and point it at the QR on the payment page.'],
                    ['t' => 'Confirm the payment', 'd' => 'The amount is filled in for you - check it and confirm.'],
                    ['t' => 'Balance updated', 'd' => 'Your balance is credited automatically, usually within a few minutes.'],
                ],
                'tips' => [
                    'Every QR code is valid for one payment and expires after 15 minutes.',
                    'Do not change the amount in your banking app - a different amount cannot be matched.',
                    'You only need to upload a slip if your balance has not changed after 10 minutes.',
                ],
                'faq' => [
                    ['q' => 'My QR code expired.', 'a' => 'Go back, choose the amount again and a fresh QR code is created. Never pay an expired code.'],
                    ['q' => 'Do I need to upload a slip?', 'a' => 'Not normally. The payment is matched automatically; the slip is only needed if the deposit stays pending.'],
                ],
            ],
        ];
    }

    /**
     * Where the player must pay for one deposit.  $reference is the payment reference of this deposit.
     *
     * @return array{rows: array<int, array{label:string,value:string}>, copy?: string, qr?: array<string, mixed>}
     */
    protected function paymentDetailsSource(string $method, float $amount, string $reference): array
    {
        return match ($method) {
            'bank-transfer' => ['rows' => [
                ['label' => 'Bank', 'value' => 'Bangkok Bank'],
                ['label' => 'Account Number', 'value' => '123-456-7890'],
                ['label' => 'Account Name', 'value' => 'Thai Lottery Co., Ltd.'],
            ], 'copy' => '1234567890'],
            'promptpay' => ['rows' => [
                ['label' => 'PromptPay ID', 'value' => '081-234-5678'],
                ['label' => 'Account Name', 'value' => 'Thai Lottery Co., Ltd.'],
            ], 'copy' => '0812345678', 'qr' => ['image' => null, 'sample' => true]],
            'truemoney' => ['rows' => [
                ['label' => 'Wallet Number', 'value' => '089-765-4321'],
                ['label' => 'Wallet Name', 'value' => 'Thai Lottery Co., Ltd.'],
            ], 'copy' => '0897654321'],
            'qr-payment' => ['rows' => [
                ['label' => 'Pay To', 'value' => 'Thai Lottery Co., Ltd.'],
            ], 'qr' => ['image' => null, 'sample' => true]],
            default => ['rows' => []],
        };
    }

    /**
     * Coins accepted for crypto deposits.  rate = THB per 1 coin.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function cryptoSource(): array
    {
        return [
            ['key' => 'USDT', 'label' => 'Tether', 'rate' => 34.20, 'decimals' => 2, 'networks' => [
                ['key' => 'TRC20', 'label' => 'TRON (TRC20)', 'address' => 'TSampleUsdtAddressReplaceWithYours0001', 'min' => 10, 'confirmations' => 20],
                ['key' => 'ERC20', 'label' => 'Ethereum (ERC20)', 'address' => '0xSampleUsdtAddressReplaceWithYours0002', 'min' => 20, 'confirmations' => 12],
                ['key' => 'BEP20', 'label' => 'BNB Smart Chain (BEP20)', 'address' => '0xSampleUsdtAddressReplaceWithYours0003', 'min' => 10, 'confirmations' => 15],
            ]],
            ['key' => 'BTC', 'label' => 'Bitcoin', 'rate' => 3450000.00, 'decimals' => 6, 'networks' => [
                ['key' => 'BTC', 'label' => 'Bitcoin', 'address' => 'bc1qsamplebtcaddressreplacewithyours0004', 'min' => 0.0005, 'confirmations' => 2],
            ]],
            ['key' => 'ETH', 'label' => 'Ethereum', 'rate' => 118000.00, 'decimals' => 5, 'networks' => [
                ['key' => 'ERC20', 'label' => 'Ethereum (ERC20)', 'address' => '0xSampleEthAddressReplaceWithYours0005', 'min' => 0.005, 'confirmations' => 12],
            ]],
        ];
    }

    /**
     * Withdrawal methods.  Keys: key,label,icon,select_icon,time,time_long,min,max,fee_pct,fee_flat,fee_label,note,
     * account_hint, fields[{name,label,type,placeholder,options?,pattern?,hint?}]
     *
     * @return array<int, array<string, mixed>>
     */
    protected function withdrawMethodsSource(): array
    {
        $nameField = ['name' => 'account_name', 'label' => 'Account holder name', 'type' => 'text', 'placeholder' => 'Name exactly as registered', 'hint' => 'Must match the name on your player account.'];

        return [
            [
                'key' => 'bank-transfer', 'label' => 'Bank Transfer', 'icon' => 'w-bank.png', 'select_icon' => 'sel-bank.png',
                'time' => '1-24 hrs', 'time_long' => '1–24 hours', 'min' => 500, 'max' => 200000, 'fee_pct' => 0, 'fee_flat' => 0, 'fee_label' => 'No fee',
                'note' => 'Paid to a Thai bank account in your own name.', 'account_hint' => 'Bank account',
                'fields' => [
                    ['name' => 'bank', 'label' => 'Bank', 'type' => 'select', 'placeholder' => 'Select your bank'],
                    ['name' => 'account_number', 'label' => 'Account number', 'type' => 'text', 'placeholder' => '10–12 digits', 'pattern' => '[0-9\- ]{10,15}', 'hint' => 'Digits only, dashes are fine.'],
                    $nameField,
                ],
            ],
            [
                'key' => 'promptpay', 'label' => 'PromptPay', 'icon' => 'w-promptpay.png', 'select_icon' => 'm-promptpay.png',
                'time' => '1-12 hrs', 'time_long' => '1–12 hours', 'min' => 500, 'max' => 100000, 'fee_pct' => 0, 'fee_flat' => 0, 'fee_label' => 'No fee',
                'note' => 'Paid to the mobile number or ID registered with PromptPay.', 'account_hint' => 'PromptPay ID',
                'fields' => [
                    ['name' => 'promptpay_id', 'label' => 'PromptPay ID', 'type' => 'text', 'placeholder' => 'Mobile number or national ID', 'pattern' => '[0-9\- ]{10,17}', 'hint' => 'The mobile number or ID registered with PromptPay.'],
                    $nameField,
                ],
            ],
            [
                'key' => 'truemoney', 'label' => 'TrueMoney', 'icon' => 'w-truemoney.png', 'select_icon' => 'm-truemoney.png',
                'time' => '1-24 hrs', 'time_long' => '1–24 hours', 'min' => 500, 'max' => 50000, 'fee_pct' => 0, 'fee_flat' => 0, 'fee_label' => 'No fee',
                'note' => 'Paid to a TrueMoney Wallet registered in your own name.', 'account_hint' => 'TrueMoney Wallet',
                'fields' => [
                    ['name' => 'wallet_phone', 'label' => 'Wallet mobile number', 'type' => 'text', 'placeholder' => '08x-xxx-xxxx', 'pattern' => '[0-9\- ]{9,12}', 'hint' => 'The mobile number of your TrueMoney Wallet.'],
                    $nameField,
                ],
            ],
            [
                'key' => 'crypto', 'label' => 'Crypto', 'icon' => 'w-bitcoin.png', 'select_icon' => 'm-bitcoin.png',
                'time' => '1-24 hrs', 'time_long' => '1–24 hours', 'min' => 1000, 'max' => 500000, 'fee_pct' => 0, 'fee_flat' => 25, 'fee_label' => '฿25 network fee',
                'note' => 'Paid in USDT to your own wallet; double-check the network.', 'account_hint' => 'Crypto wallet',
                'fields' => [
                    ['name' => 'network', 'label' => 'Coin / network', 'type' => 'select', 'placeholder' => 'Select a network', 'options' => ['USDT · TRC20', 'USDT · ERC20', 'USDT · BEP20']],
                    ['name' => 'address', 'label' => 'Wallet address', 'type' => 'text', 'placeholder' => 'Paste your wallet address', 'hint' => 'Check every character - transfers to a wrong address cannot be reversed.'],
                    ['name' => 'label', 'label' => 'Label (optional)', 'type' => 'text', 'placeholder' => 'e.g. My Binance wallet'],
                ],
            ],
        ];
    }

    /**
     * Saved payout accounts of the player.  Keys: id,method,title (bank / wallet / coin),number (already masked),
     * name,default,status(verified|review)
     *
     * @return array<int, array<string, mixed>>
     */
    protected function bankAccountsSource(): array
    {
        return [
            ['id' => 'a1', 'method' => 'bank-transfer', 'title' => 'Bangkok Bank', 'number' => 'xxx-x-x6789-0', 'name' => 'Ainul Islam', 'default' => true, 'status' => 'verified'],
            ['id' => 'a2', 'method' => 'bank-transfer', 'title' => 'Kasikornbank', 'number' => 'xxx-x-x5432-1', 'name' => 'Ainul Islam', 'default' => false, 'status' => 'verified'],
            ['id' => 'a3', 'method' => 'promptpay', 'title' => 'PromptPay', 'number' => '081-xxx-5678', 'name' => 'Ainul Islam', 'default' => true, 'status' => 'verified'],
            ['id' => 'a4', 'method' => 'truemoney', 'title' => 'TrueMoney Wallet', 'number' => '089-xxx-4321', 'name' => 'Ainul Islam', 'default' => true, 'status' => 'review'],
            ['id' => 'a5', 'method' => 'crypto', 'title' => 'USDT · TRC20', 'number' => 'TQn9…x7Kd', 'name' => 'My USDT wallet', 'default' => true, 'status' => 'verified'],
        ];
    }

    /** @return array<int, string> banks offered when a bank account is added */
    protected function banksSource(): array
    {
        return [
            'Bangkok Bank', 'Kasikornbank', 'Krungthai Bank', 'Siam Commercial Bank (SCB)', 'Krungsri (Bank of Ayudhya)',
            'TMBThanachart Bank (ttb)', 'Government Savings Bank (GSB)', 'CIMB Thai', 'Kiatnakin Phatra Bank', 'UOB Thailand',
            'Land and Houses Bank', 'Bank for Agriculture and Agricultural Cooperatives (BAAC)',
        ];
    }

    /**
     * Every transaction of the player, newest first.  Keys: id,at(ISO),type(deposit|withdraw),method(key),amount,fee,
     * status(completed|pending|processing|failed|rejected|cancelled),reference,account?,note?
     *
     * @return array<int, array<string, mixed>>
     */
    protected function transactionsSource(): array
    {
        $t = static fn (string $id, string $at, string $type, string $method, float $amount, float $fee, string $status, string $ref, ?string $account = null, ?string $note = null): array => [
            'id' => $id, 'at' => $at, 'type' => $type, 'method' => $method, 'amount' => $amount, 'fee' => $fee,
            'status' => $status, 'reference' => $ref, 'account' => $account, 'note' => $note,
        ];

        return [
            $t('DEP-251108-0457', '2025-11-08T20:45:00+07:00', 'deposit', 'bank-transfer', 1000, 0, 'completed', 'TL251108A1F3', 'Bangkok Bank · 123-456-7890'),
            $t('WDR-251108-0123', '2025-11-08T14:12:00+07:00', 'withdraw', 'promptpay', 5000, 0, 'completed', 'WD251108B7C2', 'PromptPay · 081-xxx-5678'),
            $t('DEP-251107-0391', '2025-11-07T21:30:00+07:00', 'deposit', 'promptpay', 500, 0, 'completed', 'TL251107C4D8', 'PromptPay · 081-234-5678'),
            $t('DEP-251107-0212', '2025-11-07T09:05:00+07:00', 'deposit', 'bank-transfer', 3000, 0, 'pending', 'TL251107D9A0', 'Bangkok Bank · 123-456-7890', 'Your slip is being checked. This usually takes a few minutes.'),
            $t('WDR-251106-0098', '2025-11-06T18:40:00+07:00', 'withdraw', 'bank-transfer', 2000, 0, 'processing', 'WD251106E1B5', 'Bangkok Bank · xxx-x-x6789-0', 'Your withdrawal was approved and is being sent to your bank.'),
            $t('DEP-251105-0344', '2025-11-05T22:10:00+07:00', 'deposit', 'truemoney', 300, 0, 'failed', 'TL251105F2C6', 'TrueMoney · 089-765-4321', 'The payment was not received within the time limit.'),
            $t('DEP-251105-0187', '2025-11-05T11:25:00+07:00', 'deposit', 'crypto', 10000, 0, 'completed', 'TL251105A8E4', 'USDT · TRC20', null),
            $t('WDR-251104-0076', '2025-11-04T16:02:00+07:00', 'withdraw', 'truemoney', 1000, 0, 'rejected', 'WD251104B3F9', 'TrueMoney · 089-xxx-4321', 'The wallet name does not match your registered name.'),
            $t('DEP-251103-0265', '2025-11-03T20:15:00+07:00', 'deposit', 'qr-payment', 100, 0, 'completed', 'TL251103C7A2', 'QR Payment'),
            $t('WDR-251102-0054', '2025-11-02T13:55:00+07:00', 'withdraw', 'bank-transfer', 500, 0, 'cancelled', 'WD251102D6E1', 'Kasikornbank · xxx-x-x5432-1', 'You cancelled this request before it was approved.'),
            $t('DEP-251101-0149', '2025-11-01T19:20:00+07:00', 'deposit', 'bank-transfer', 1000, 0, 'completed', 'TL251101E5B7', 'Bangkok Bank · 123-456-7890'),
            $t('WDR-251030-0031', '2025-10-30T08:40:00+07:00', 'withdraw', 'crypto', 3000, 25, 'completed', 'WD251030F8D3', 'USDT · TRC20'),
            $t('DEP-251029-0120', '2025-10-29T17:05:00+07:00', 'deposit', 'promptpay', 2000, 0, 'completed', 'TL251029A2C9', 'PromptPay · 081-234-5678'),
            $t('DEP-251027-0088', '2025-10-27T10:30:00+07:00', 'deposit', 'qr-payment', 500, 0, 'completed', 'TL251027B4E6', 'QR Payment'),
        ];
    }

    /** Texts of the Processing Information page (the numbers come from the methods above). */
    protected function infoSource(): array
    {
        return [
            'rules' => [
                'The name on the paying account must match the name on your player account.',
                'Transfer the exact amount shown on the payment page, including satang.',
                'Only one withdrawal request can be processed at a time.',
                'Withdrawals are paid to the same type of account you used to deposit, in your own name.',
                'Deposits are credited after the payment is verified; withdrawals are reviewed before they are sent.',
                'Requests with missing or unreadable slips are held until you contact Support.',
            ],
            'notices' => [
                ['icon' => 'fp-info', 'title' => 'Bank maintenance windows', 'text' => 'Some banks pause transfers for a short time around midnight. Deposits and withdrawals in that window can be credited a little later than usual.'],
                ['icon' => 'i-clock', 'title' => 'Processing hours', 'text' => 'Deposits are processed 24/7. Withdrawals are reviewed around the clock; large amounts may need extra verification.'],
                ['icon' => 'i-shield', 'title' => 'Your funds are protected', 'text' => 'Every request is checked against your registered details before money moves in either direction.'],
            ],
            'faq' => [
                ['q' => 'How long does a deposit take?', 'a' => 'Bank Transfer, PromptPay, TrueMoney and QR Payment deposits are normally credited within 1–5 minutes after verification. Crypto takes 1–10 minutes, depending on network confirmations.'],
                ['q' => 'How long does a withdrawal take?', 'a' => 'Between 1 and 24 hours, depending on the method (PromptPay is the fastest, normally within 12 hours).'],
                ['q' => 'Are there any fees?', 'a' => 'We charge no fees for deposits, and no fees for withdrawals except a flat network fee on crypto withdrawals. Your bank or wallet provider may add their own charges.'],
                ['q' => 'Why was my withdrawal rejected?', 'a' => 'The most common reason is an account name that does not match your registered name. Open the transaction in History to see the reason, then add a matching account and try again.'],
                ['q' => 'What is the daily withdrawal limit?', 'a' => 'The limit is shown on the Withdrawal Request page and depends on your account level.'],
                ['q' => 'My deposit is still pending.', 'a' => 'Check that the slip is clear and shows the amount, date and time. If it stays pending after 15 minutes, contact 24/7 Support.'],
            ],
        ];
    }

    /** Channels, security points and texts of the Support page. */
    protected function supportSource(): array
    {
        return [
            'online' => true,
            'channels' => [
                ['key' => 'chat', 'icon' => 'fp-chat', 'label' => 'Live Chat', 'value' => 'Average reply under 1 minute', 'hours' => '24/7', 'cta' => 'Start chat', 'href' => '#', 'primary' => true],
                ['key' => 'line', 'icon' => 'i-users', 'label' => 'LINE Official', 'value' => '@thailottery', 'hours' => '24/7', 'cta' => 'Add on LINE', 'href' => 'https://line.me/R/ti/p/@thailottery'],
                ['key' => 'telegram', 'icon' => 'fp-send', 'label' => 'Telegram', 'value' => '@thailottery_support', 'hours' => '24/7', 'cta' => 'Open Telegram', 'href' => 'https://t.me/thailottery_support'],
                ['key' => 'email', 'icon' => 'fp-mail', 'label' => 'Email', 'value' => 'support@thailottery.example', 'hours' => 'Reply within 24 hours', 'cta' => 'Send email', 'href' => 'mailto:support@thailottery.example'],
                ['key' => 'phone', 'icon' => 'fp-phone', 'label' => 'Phone', 'value' => '+66 2 000 0000', 'hours' => '09:00 – 21:00 ICT', 'cta' => 'Call us', 'href' => 'tel:+6620000000'],
            ],
            'security' => [
                ['icon' => 'i-lock', 'title' => 'Encrypted connection', 'text' => 'Everything you send - amounts, slips and account details - travels over an encrypted HTTPS connection.'],
                ['icon' => 'i-shield', 'title' => 'Account protection', 'text' => 'Payouts only go to accounts in your own name, and every new account is verified before it can be used.'],
                ['icon' => 'i-bolt', 'title' => 'Fraud monitoring', 'text' => 'Unusual deposits and withdrawals are flagged automatically and checked by our team before money moves.'],
                ['icon' => 'i-check', 'title' => 'Verified payment partners', 'text' => 'Deposits are received only on the accounts and wallets shown on your payment page - never anywhere else.'],
            ],
            'tips' => [
                'Never share your password, withdrawal PIN or one-time codes - support will never ask for them.',
                'Only pay to the account shown on your own payment page. Ignore messages from anyone asking you to pay elsewhere.',
                'Keep your slips and transaction IDs; they are the fastest way for support to find your payment.',
                'Use only the official links and channels listed on this page.',
            ],
            'topics' => ['Deposit', 'Withdrawal', 'Bank account', 'Slip verification', 'Security', 'Other'],
            'faq' => [
                ['q' => 'How do I report a payment problem?', 'a' => 'Open the transaction in Transaction History and copy its ID, then message us on Live Chat or use the form on this page.'],
                ['q' => 'Is it safe to upload my slip?', 'a' => 'Yes. Slips are sent over an encrypted connection and only used to verify your payment.'],
                ['q' => 'Can support change my payout account?', 'a' => 'No. For your protection payout accounts can only be added or removed by you, from Bank Account Selection.'],
            ],
        ];
    }

    /* ====================================================================================================
     * 2. PAGES  -  what the views need
     * ==================================================================================================== */

    /** Light state for every inner page: only what the shell (header) and gold-center.js need. */
    public function shell(): array
    {
        return [
            'user' => $this->user(),
            'tz' => self::TZ,
            'tz_label' => self::TZ_LABEL,
            'currency' => self::CURRENCY,
        ];
    }

    /** The full FundsState shown by the hub (player.funds.index) and returned by the JSON endpoint. */
    public function hub(): array
    {
        $dep = $this->depositMethodsSource();
        $wd = $this->withdrawMethodsSource();
        $history = [];
        foreach (array_slice($this->transactionsSource(), 0, 1) as $tx) {
            $history[] = [
                'id' => $tx['id'], 'at' => $tx['at'], 'type' => $tx['type'], 'type_label' => ucfirst($tx['type']),
                'amount' => $tx['amount'], 'status' => $tx['status'], 'status_label' => self::STATUS_LABEL[$tx['status']] ?? ucfirst($tx['status']),
                'href' => FundsView::url('player.funds.history.show', '/player/funds/history/' . $tx['id'], ['id' => $tx['id']]),
            ];
        }

        $payments = [];
        foreach ($dep as $m) {
            $d = $this->paymentDetailsSource($m['key'], 0.0, '');
            if ($d['rows'] !== []) {
                $payments[$m['key']] = ['rows' => $d['rows'], 'copy' => $d['copy'] ?? ''];
            }
        }

        $accounts = [];
        foreach ($this->bankAccountsSource() as $a) {
            $accounts[] = ['id' => $a['id'], 'label' => $a['title'] . ' - ' . $a['number'], 'selected' => false];
        }

        return $this->shell() + [
            'deposit' => [
                'selected' => 'bank-transfer',
                'quick_amounts' => [100, 300, 500, 1000],
                'default_amount' => 1000,
                'methods' => array_map(fn (array $m): array => [
                    'key' => $m['key'], 'label' => $m['label'], 'speed' => $m['speed'], 'eta' => $m['eta'],
                    'icon' => $m['icon'], 'select_icon' => $m['select_icon'], 'min' => $m['min'], 'max' => $m['max'],
                    'href' => FundsView::url('player.funds.deposit.method', '/player/funds/deposit/' . $m['key'], ['method' => $m['key']]),
                ], $dep),
                'payment_details' => $payments,
            ],
            'withdraw' => [
                'selected' => 'bank-transfer',
                'quick_amounts' => [500, 1000, 5000, 10000],
                'default_amount' => 5000,
                'methods' => array_map(fn (array $m): array => [
                    'key' => $m['key'], 'label' => $m['label'], 'time' => $m['time'], 'icon' => $m['icon'], 'select_icon' => $m['select_icon'],
                    'href' => FundsView::url('player.funds.withdraw.accounts', '/player/funds/withdraw/accounts?method=' . $m['key'], ['method' => $m['key']]),
                ], $wd),
                'bank_accounts' => $accounts,
            ],
            'history' => $history,
            'history_limit' => 1,
            'info' => [
                'items' => [
                    ['label' => 'Minimum Deposit', 'value' => self::CURRENCY['symbol'] . '100'],
                    ['label' => 'Minimum Withdrawal', 'value' => self::CURRENCY['symbol'] . '500'],
                    ['label' => 'Processing Time', 'value' => '1-24 Hours'],
                    ['label' => 'No Fees for Most Methods', 'value' => ''],
                ],
                'href' => FundsView::url('player.funds.info', '/player/funds/info'),
            ],
            'trust' => [
                ['key' => 'secure', 'icon' => 'f-shield.png', 'l1' => 'Secure', 'l2' => '& Encrypted', 'href' => FundsView::url('player.funds.support', '/player/funds/support')],
                ['key' => 'fast', 'icon' => 'f-bolt.png', 'l1' => 'Fast', 'l2' => 'Processing', 'href' => FundsView::url('player.funds.support', '/player/funds/support')],
                ['key' => 'support', 'icon' => 'f-headset.png', 'l1' => '24/7', 'l2' => 'Support', 'href' => FundsView::url('player.funds.support', '/player/funds/support')],
            ],
        ];
    }

    /** @return array<int, string> */
    public function depositMethodKeys(): array
    {
        return array_column($this->depositMethodsSource(), 'key');
    }

    /** @return array<int, string> */
    public function withdrawMethodKeys(): array
    {
        return array_column($this->withdrawMethodsSource(), 'key');
    }

    /** One deposit method (the five method pages) or null when the key is unknown. */
    public function depositMethod(string $key): ?array
    {
        $methods = $this->depositMethodsSource();
        $method = $this->find($methods, $key);
        if ($method === null) {
            return null;
        }
        $method['fee_label'] = $this->feeLabel($method);

        $page = [
            'method' => $method,
            'tabs' => $this->tabs($methods, $key, 'deposit'),
            'chips' => [100, 300, 500, 1000, 3000, 5000],
            'amount' => max((float) $method['min'], 1000.0),
            'banks' => [],
            'coins' => [],
            'qr' => null,
        ];
        if ($key === 'bank-transfer') {
            $page['banks'] = ['Bangkok Bank', 'Kasikornbank', 'Krungthai Bank', 'SCB', 'Krungsri', 'ttb', 'GSB', 'CIMB Thai'];
        }
        if ($key === 'crypto') {
            $page['coins'] = $this->cryptoSource();
        }
        if ($key === 'qr-payment') {
            $page['qr'] = ['image' => null, 'sample' => true, 'svg' => $this->placeholderQr('qr-method')];
        }

        return $page;
    }

    /** Deposit Amount Selection. */
    public function depositAmount(?string $method, ?float $amount): array
    {
        $methods = $this->depositMethodsSource();
        $selected = $this->find($methods, (string) $method) ?? ($methods[0] ?? ['key' => '']);
        foreach ($methods as &$m) {
            $m['fee_label'] = $this->feeLabel($m);
        }
        unset($m);

        return [
            'methods' => $methods,
            'selected' => $selected['key'],
            'chips' => [100, 300, 500, 1000, 3000, 5000, 10000, 20000],
            'amount' => $amount !== null && $amount > 0 ? $amount : 1000.0,
            'defaults' => ['amount' => 1000.0],
        ];
    }

    /**
     * Payment Details & Slip Verification.  Returns null when the method is unknown.
     * In production the reference / expiry come from the deposit your API creates for this page.
     * $reference (added): the reference of a deposit that already exists (?ref=...); the sample just reuses it.
     */
    public function depositPayment(?string $method, ?float $amount, ?string $reference = null): ?array
    {
        $methods = $this->depositMethodsSource();
        $m = $this->find($methods, (string) $method) ?? ($methods[0] ?? null);
        if ($m === null) {
            return null; // no deposit method is available at all (live mode: every rail is closed)
        }
        $amount = $amount !== null && $amount > 0 ? round($amount, 2) : 1000.0;
        $fee = $this->fee($amount, (float) $m['fee_pct'], (float) $m['fee_flat']);
        $reference = $reference !== null && trim($reference) !== '' ? trim($reference) : $this->reference($m['key'], $amount);
        $details = $this->paymentDetailsSource($m['key'], $amount, $reference);

        $qr = $details['qr'] ?? null;
        if (is_array($qr)) {
            $qr['svg'] = ($qr['image'] ?? null) ? null : $this->placeholderQr($m['key'] . $amount);
        }

        $crypto = null;
        if ($m['key'] === 'crypto') {
            $crypto = ['coins' => $this->cryptoSource(), 'coin' => 'USDT', 'network' => 'TRC20'];
            $qr = ['image' => null, 'sample' => true, 'svg' => $this->placeholderQr('crypto' . $amount)];
        }

        $expires = (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->modify('+' . self::PAYMENT_MINUTES . ' minutes');

        return [
            'method' => $m + ['fee_label' => $this->feeLabel($m)],
            'tabs' => $this->tabs($methods, $m['key'], 'deposit'),
            'amount' => $amount,
            'fee' => $fee,
            'credit' => round($amount - $fee, 2),
            'reference' => $reference,
            'expires_at' => $expires->format(DATE_ATOM),
            'expires_seconds' => self::PAYMENT_MINUTES * 60,
            'rows' => $details['rows'],
            'copy' => $details['copy'] ?? '',
            'qr' => $qr,
            'crypto' => $crypto,
            'proof' => $m['proof'],
            'slip' => ['max_mb' => static::slipMaxMb(), 'accept' => static::slipAccept()],
            'checks' => [
                'The slip shows the amount you transferred',
                'The date and time of the transfer are visible',
                'The sender and receiver names are readable',
                'The image is not cropped, edited or blurry',
            ],
            'how' => $this->payHow($m['key']),
        ];
    }

    /** Withdrawal Methods. */
    public function withdrawMethods(?string $selected): array
    {
        $methods = $this->withdrawMethodsSource();
        foreach ($methods as &$m) {
            $m['fee_label'] = $this->feeLabel($m);
            $m['href'] = FundsView::url('player.funds.withdraw.accounts', '/player/funds/withdraw/accounts?method=' . $m['key'], ['method' => $m['key']]);
        }
        unset($m);

        return [
            'methods' => $methods,
            'selected' => $this->find($methods, (string) $selected)['key'] ?? null,
            'balance' => $this->balanceView(),
            'rules' => [
                'Your account name must match the name on the withdrawal account.',
                'Only one withdrawal can be processed at a time.',
                'Withdrawals are reviewed first, then sent - the time shown is from approval.',
                'Make sure your payout account is verified before you request.',
            ],
        ];
    }

    /** Bank Account Selection.  Null when the method is unknown. */
    public function withdrawAccounts(?string $method, ?string $selected): ?array
    {
        $methods = $this->withdrawMethodsSource();
        $m = $method === null || $method === '' ? ($methods[0] ?? null) : $this->find($methods, $method);
        if ($m === null) {
            return null;
        }
        $accounts = array_values(array_filter($this->bankAccountsSource(), static fn (array $a): bool => $a['method'] === $m['key']));
        $selectedId = null;
        foreach ($accounts as $a) {
            if ((string) $selected === $a['id']) {
                $selectedId = $a['id'];
            }
        }
        if ($selectedId === null) {
            foreach ($accounts as $a) {
                if ($a['default']) {
                    $selectedId = $a['id'];
                }
            }
        }
        $m['fee_label'] = $this->feeLabel($m);

        return [
            'method' => $m,
            'tabs' => $this->tabs($methods, $m['key'], 'withdraw'),
            'accounts' => $accounts,
            'selected' => $selectedId,
            'banks' => $this->banksSource(),
            'fields' => $m['fields'],
        ];
    }

    /** Withdrawal Request.  Null when the method is unknown. */
    public function withdrawRequest(?string $method, ?string $account, ?float $amount): ?array
    {
        $methods = $this->withdrawMethodsSource();
        $m = $method === null || $method === '' ? ($methods[0] ?? null) : $this->find($methods, $method);
        if ($m === null) {
            return null;
        }
        $m['fee_label'] = $this->feeLabel($m);
        $balance = $this->balanceView();
        $chosen = null;
        $accounts = array_values(array_filter($this->bankAccountsSource(), static fn (array $a): bool => $a['method'] === $m['key']));
        foreach ($accounts as $a) {
            if ((string) $account === $a['id']) {
                $chosen = $a;
            }
        }
        if ($chosen === null) {
            foreach ($accounts as $a) {
                if ($a['default']) {
                    $chosen = $a;
                }
            }
        }
        // daily_left is null when the backend has no daily limit (live mode): then only the method maximum and the balance cap the amount
        $caps = [(float) $m['max'], (float) $balance['available']];
        if (($balance['daily_left'] ?? null) !== null) {
            $caps[] = (float) $balance['daily_left'];
        }
        $max = min($caps);

        return [
            'method' => $m,
            'account' => $chosen,
            'accounts' => $accounts,
            'balance' => $balance,
            'chips' => [500, 1000, 5000, 10000],
            'amount' => $amount !== null && $amount > 0 ? $amount : max((float) $m['min'], min(5000.0, $max)),
            'max' => $max,
            'requires_pin' => $this->requiresWithdrawalPin(),
        ];
    }

    /**
     * Transaction History & Status (list).
     *
     * @param  array{type?:?string,status?:?string,from?:?string,to?:?string,q?:?string}  $filters
     */
    public function history(array $filters, int $page): array
    {
        $all = $this->transactionsSource();
        $type = (string) ($filters['type'] ?? '');
        $status = (string) ($filters['status'] ?? '');
        $from = (string) ($filters['from'] ?? '');
        $to = (string) ($filters['to'] ?? '');
        $q = mb_strtolower(trim((string) ($filters['q'] ?? '')));

        $rows = array_values(array_filter($all, function (array $t) use ($type, $status, $from, $to, $q): bool {
            if ($type !== '' && $t['type'] !== $type) {
                return false;
            }
            if ($status !== '') {
                $group = match ($status) {
                    'pending' => ['pending', 'processing'],
                    'failed' => ['failed', 'rejected', 'cancelled'],
                    default => [$status],
                };
                if (! in_array($t['status'], $group, true)) {
                    return false;
                }
            }
            $day = substr($t['at'], 0, 10);
            if ($from !== '' && $day < $from) {
                return false;
            }
            if ($to !== '' && $day > $to) {
                return false;
            }
            if ($q !== '') {
                $hay = mb_strtolower($t['id'] . ' ' . $t['reference'] . ' ' . $this->methodLabel($t['type'], $t['method']) . ' ' . $t['amount']);
                if (! str_contains($hay, $q)) {
                    return false;
                }
            }

            return true;
        }));

        $total = count($rows);
        $pages = max(1, (int) ceil($total / self::HISTORY_PER_PAGE));
        $page = min(max(1, $page), $pages);
        $slice = array_slice($rows, ($page - 1) * self::HISTORY_PER_PAGE, self::HISTORY_PER_PAGE);

        $deposited = 0.0;
        $withdrawn = 0.0;
        $pending = 0;
        $failed = 0;
        foreach ($all as $t) {
            if ($t['status'] === 'completed') {
                if ($t['type'] === 'deposit') {
                    $deposited += (float) $t['amount'];
                } else {
                    $withdrawn += (float) $t['amount'];
                }
            }
            if (in_array($t['status'], ['pending', 'processing'], true)) {
                $pending++;
            }
            if (in_array($t['status'], ['failed', 'rejected', 'cancelled'], true)) {
                $failed++;
            }
        }

        return [
            'rows' => array_map(fn (array $t): array => $this->txView($t), $slice),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'per_page' => self::HISTORY_PER_PAGE,
            'filters' => ['type' => $type, 'status' => $status, 'from' => $from, 'to' => $to, 'q' => (string) ($filters['q'] ?? '')],
            'kpis' => ['deposited' => $deposited, 'withdrawn' => $withdrawn, 'pending' => $pending, 'failed' => $failed, 'count' => count($all)],
            'types' => ['' => 'All types', 'deposit' => 'Deposits', 'withdraw' => 'Withdrawals'],
            'statuses' => ['' => 'All statuses', 'completed' => 'Completed', 'pending' => 'Pending / Processing', 'failed' => 'Failed / Rejected / Cancelled'],
            'detail' => null,
        ];
    }

    /** One transaction with its status timeline (History page with an id).  Null when unknown. */
    public function transaction(string $id): ?array
    {
        foreach ($this->transactionsSource() as $t) {
            if ($t['id'] === $id) {
                return $this->txView($t) + ['timeline' => $this->timeline($t)];
            }
        }

        return null;
    }

    /** Processing Information. */
    public function info(): array
    {
        $src = $this->infoSource();
        $dep = [];
        foreach ($this->depositMethodsSource() as $m) {
            $dep[] = ['key' => $m['key'], 'label' => $m['label'], 'icon' => $m['icon'], 'time' => $m['eta_long'], 'min' => $m['min'], 'max' => $m['max'], 'fee' => $this->feeLabel($m)];
        }
        $wd = [];
        foreach ($this->withdrawMethodsSource() as $m) {
            $wd[] = ['key' => $m['key'], 'label' => $m['label'], 'icon' => $m['icon'], 'time' => $m['time_long'], 'min' => $m['min'], 'max' => $m['max'], 'fee' => $this->feeLabel($m)];
        }

        return ['deposit' => $dep, 'withdraw' => $wd] + $src + ['balance' => $this->balanceView()];
    }

    /** Secure Payment & 24/7 Support. */
    public function support(): array
    {
        return $this->supportSource();
    }

    /* ====================================================================================================
     * 3. WRITES  -  replace with your API (these sample versions save nothing)
     * ==================================================================================================== */

    /**
     * The player confirms a deposit (slip uploaded or transaction hash entered).
     * $input: method, amount, reference, txid?, sent_at?, sender_last4?, coin?, network?
     *
     * @return array{ok:bool,id:?string,message:string}  id = the new transaction id (opens its page in History), or null
     */
    public function createDeposit(array $input, ?UploadedFile $slip): array
    {
        return ['ok' => true, 'id' => null, 'message' => 'Your deposit was submitted for verification. You can follow its status below.'];
    }

    /**
     * The player requests a withdrawal.  $input: method, account, amount, pin?
     *
     * @return array{ok:bool,id:?string,message:string}
     */
    public function createWithdrawal(array $input): array
    {
        return ['ok' => true, 'id' => null, 'message' => 'Your withdrawal request was submitted. You can follow its status below.'];
    }

    /**
     * The player adds a payout account.  $input: method + the fields of that method (bank, account_number, account_name ...), default?
     *
     * @return array{ok:bool,id:?string,message:string}
     */
    public function saveBankAccount(array $input): array
    {
        return ['ok' => true, 'id' => null, 'message' => 'Your account was added. It can be used after it has been verified.'];
    }

    /**
     * The player sends a message to support.  $input: topic, transaction?, message
     *
     * @return array{ok:bool,id:?string,message:string}
     */
    public function sendSupportMessage(array $input, ?UploadedFile $file): array
    {
        return ['ok' => true, 'id' => null, 'message' => 'Thank you - your message was sent. Our team will reply as soon as possible.'];
    }

    /* ====================================================================================================
     * helpers (no API here)
     * ==================================================================================================== */

    /** fee = amount * pct / 100 + flat, rounded to satang.  gold-center.js uses the same formula. */
    public static function fee(float $amount, float $pct, float $flat): float
    {
        return round($amount * $pct / 100 + $flat, 2);
    }

    /** @param  array<int, array<string, mixed>>  $items */
    protected function find(array $items, string $key): ?array
    {
        foreach ($items as $item) {
            if (($item['key'] ?? null) === $key) {
                return $item;
            }
        }

        return null;
    }

    protected function feeLabel(array $m): string
    {
        if (isset($m['fee_label']) && $m['fee_label'] !== '') {
            return (string) $m['fee_label'];
        }

        return ((float) ($m['fee_pct'] ?? 0)) > 0 || ((float) ($m['fee_flat'] ?? 0)) > 0 ? 'Fee applies' : 'No fee';
    }

    /** the method switcher shown at the top of the method / account pages */
    protected function tabs(array $methods, string $current, string $flow): array
    {
        $tabs = [];
        foreach ($methods as $m) {
            $tabs[] = [
                'key' => $m['key'], 'label' => $m['label'], 'icon' => $m['select_icon'] ?? $m['icon'], 'on' => $m['key'] === $current,
                'href' => $flow === 'deposit'
                    ? FundsView::url('player.funds.deposit.method', '/player/funds/deposit/' . $m['key'], ['method' => $m['key']])
                    : FundsView::url('player.funds.withdraw.accounts', '/player/funds/withdraw/accounts?method=' . $m['key'], ['method' => $m['key']]),
            ];
        }

        return $tabs;
    }

    protected function balanceView(): array
    {
        $b = $this->balance();

        // live mode: the backend has no daily withdrawal limit -> daily_limit is null -> daily_left is null (views hide it)
        if (($b['daily_limit'] ?? null) === null) {
            return $b + ['daily_left' => null];
        }

        return $b + ['daily_left' => max(0.0, round($b['daily_limit'] - ($b['daily_used'] ?? 0.0), 2))];
    }

    protected function methodLabel(string $type, string $key): string
    {
        $list = $type === 'deposit' ? $this->depositMethodsSource() : $this->withdrawMethodsSource();

        return (string) ($this->find($list, $key)['label'] ?? FundsView::title($key));
    }

    /** a transaction row as the History page shows it */
    protected function txView(array $t): array
    {
        $dep = $t['type'] === 'deposit';
        $methods = $dep ? $this->depositMethodsSource() : $this->withdrawMethodsSource();
        $m = $this->find($methods, $t['method']);

        return $t + [
            'type_label' => $dep ? 'Deposit' : 'Withdraw',
            'method_label' => (string) ($m['label'] ?? FundsView::title($t['method'])),
            'method_icon' => (string) ($m['select_icon'] ?? ($m['icon'] ?? '')),
            'status_label' => self::STATUS_LABEL[$t['status']] ?? FundsView::title($t['status']),
            'net' => round((float) $t['amount'] - (float) $t['fee'], 2),
            'href' => FundsView::url('player.funds.history.show', '/player/funds/history/' . $t['id'], ['id' => $t['id']]),
        ];
    }

    /**
     * Status timeline of a transaction.  state: done | current | todo | failed
     *
     * @return array<int, array{label:string,text:string,at:?string,state:string}>
     */
    protected function timeline(array $t): array
    {
        $at = new DateTimeImmutable($t['at']);
        $when = static fn (int $min): string => $at->modify('+' . $min . ' minutes')->format(DATE_ATOM);
        $status = (string) $t['status'];
        $bad = in_array($status, ['failed', 'rejected', 'cancelled'], true);
        $dep = $t['type'] === 'deposit';

        if ($dep) {
            $steps = [
                ['Deposit created', 'Your deposit request was created.', 0],
                ['Payment received', 'Your payment or slip was received.', 1],
                ['Verification', 'We are matching your payment with your request.', 3],
                ['Balance credited', 'The amount was added to your balance.', 4],
            ];
        } else {
            $steps = [
                ['Request submitted', 'Your withdrawal request was received.', 0],
                ['Under review', 'Our team checks the request and your account details.', 20],
                ['Sent to your account', 'The payout was approved and is on its way.', 120],
                ['Completed', 'The money arrived in your account.', 180],
            ];
        }

        // how many steps are finished
        $done = match ($status) {
            'completed' => 4,
            'processing' => $dep ? 3 : 2,
            'pending' => $dep ? 2 : 1,
            default => $dep ? 2 : 1,
        };

        $out = [];
        foreach ($steps as $i => [$label, $text, $min]) {
            if ($i < $done) {
                $state = 'done';
            } elseif ($i === $done && ! $bad) {
                $state = 'current';
            } elseif ($i === $done && $bad) {
                $state = 'failed';
            } else {
                $state = 'todo';
            }
            if ($state === 'failed') {
                $label = $status === 'cancelled' ? 'Cancelled' : ($status === 'rejected' ? 'Rejected' : 'Failed');
                $text = (string) ($t['note'] ?? 'This transaction could not be completed.');
            }
            $out[] = ['label' => $label, 'text' => $text, 'at' => in_array($state, ['done', 'failed'], true) ? $when($min) : null, 'state' => $state];
            if ($state === 'failed') {
                break;
            }
        }

        return $out;
    }

    protected function reference(string $method, float $amount): string
    {
        $date = (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->format('ymd');

        return 'TL' . $date . strtoupper(substr(md5($method . '|' . $amount), 0, 4));
    }

    /** "how to pay" lines shown next to the payment details */
    protected function payHow(string $method): array
    {
        return match ($method) {
            'bank-transfer' => [
                'Open your mobile banking app or internet banking.',
                'Transfer exactly the amount shown to the account on this page.',
                'Add the reference code in the memo / note if your bank allows it.',
                'Upload your slip on the right and press Submit.',
            ],
            'promptpay' => [
                'Open your banking app and choose PromptPay or Scan.',
                'Scan the QR code or type the PromptPay ID shown here.',
                'Check the name and the amount, then confirm the payment.',
                'Upload your slip on the right and press Submit.',
            ],
            'truemoney' => [
                'Open TrueMoney Wallet, then Transfer, then Transfer to Wallet.',
                'Enter the wallet number shown here and the exact amount.',
                'Confirm the transfer and take a screenshot of the confirmation.',
                'Upload the screenshot on the right and press Submit.',
            ],
            'crypto' => [
                'Choose the coin and the network you will send on.',
                'Copy the deposit address and send the exact coin amount.',
                'Wait for the network confirmations shown below.',
                'Paste the transaction hash (TXID) on the right and press Submit.',
            ],
            default => [
                'Open your banking app and choose Scan.',
                'Scan the QR code on this page before the timer runs out.',
                'Check the amount and confirm the payment.',
                'Your balance updates automatically; upload a slip only if it does not.',
            ],
        };
    }

    /**
     * A QR-looking picture used while no real QR code is provided (qr.image).  It is NOT scannable.
     * Your gateway normally returns the real QR as an image url or data uri: put it in qr.image and this is never shown.
     */
    protected function placeholderQr(string $seed): string
    {
        $n = 25;
        $q = 2;
        $grid = [];
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $grid[$y][$x] = ((crc32($seed . ':' . $x . ':' . $y) >> 3) & 1) === 1;
            }
        }
        $finder = static function (int $ox, int $oy) use (&$grid): void {
            for ($y = -1; $y <= 7; $y++) {
                for ($x = -1; $x <= 7; $x++) {
                    $px = $ox + $x;
                    $py = $oy + $y;
                    if ($px < 0 || $py < 0 || $px >= 25 || $py >= 25) {
                        continue;
                    }
                    $inside = $x >= 0 && $x <= 6 && $y >= 0 && $y <= 6;
                    $edge = $x === 0 || $y === 0 || $x === 6 || $y === 6;
                    $core = $x >= 2 && $x <= 4 && $y >= 2 && $y <= 4;
                    $grid[$py][$px] = $inside && ($edge || $core);
                }
            }
        };
        $finder(0, 0);
        $finder($n - 7, 0);
        $finder(0, $n - 7);
        for ($i = 8; $i < $n - 8; $i++) {
            $grid[6][$i] = $i % 2 === 0;
            $grid[$i][6] = $i % 2 === 0;
        }

        $d = '';
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($grid[$y][$x]) {
                    $d .= 'M' . ($x + $q) . ' ' . ($y + $q) . 'h1v1h-1z';
                }
            }
        }
        $size = $n + 2 * $q;

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size . '" shape-rendering="crispEdges" role="img" aria-label="Sample QR code (placeholder)">'
            . '<rect width="' . $size . '" height="' . $size . '" fill="#fff"/><path d="' . $d . '" fill="#111"/></svg>';
    }
}
