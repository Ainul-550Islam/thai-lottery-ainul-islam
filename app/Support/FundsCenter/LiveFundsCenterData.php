<?php

declare(strict_types=1);

namespace App\Support\FundsCenter;

use App\DTOs\Payment\GatewayDepositResponse;
use App\Enums\BankAccountStatus;
use App\Enums\Currency;
use App\Enums\DepositStatus;
use App\Enums\PaymentMethod;
use App\Enums\SlipVerificationStatus;
use App\Enums\ThaiBankCode;
use App\Enums\WithdrawalStatus;
use App\Exceptions\FinancialException;
use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\WithdrawalException;
use App\Exceptions\WithdrawalKycException;
use App\Models\Deposit;
use App\Models\DepositSlipVerification;
use App\Models\MemberBankAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Models\Withdrawal;
use App\Services\Account\AccountGradeService;
use App\Services\Account\MemberBankAccountService;
use App\Services\Compliance\RealMoneyGate;
use App\Services\Finance\Money;
use App\Services\Finance\WithdrawalRequestWithHoldService;
use App\Services\Payment\BankSlipVerificationService;
use App\Services\Payment\DepositCheckoutService;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PaymentInitiationService;
use App\Services\Payment\TrueMoneyWalletService;
use App\Services\Support\PublicSupportService;
use App\Services\Support\SupportCaseService;
use App\Services\Withdrawal\WithdrawalKycGateService;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Deposit & Withdrawal Center - the REAL backend version of FundsCenterData.
 *
 * Every source (balance, methods, accounts, history, support) and every write (deposit, withdrawal, bank account,
 * support message) of the sample class is replaced by a call into the existing Laravel services:
 *
 *   deposits      PaymentInitiationService::initiateDeposit  (bank transfer / PromptPay)
 *                 DepositCheckoutService::recover            (re-opens the payment page from ?ref=)
 *                 BankSlipVerificationService::verify        (slip upload)
 *                 TrueMoneyWalletService::redeemVoucher      (TrueMoney gift-voucher link)
 *   withdrawals   WithdrawalRequestWithHoldService::request + WithdrawalKycGateService (the same two steps as
 *                 App\Http\Controllers\Api\V1\WithdrawalController)
 *   bank accounts MemberBankAccountService (list / add; only verified accounts can be paid)
 *   support       SupportCaseService::create, PublicSupportService::contact
 *   history       the player's own deposits + withdrawals tables (read only)
 *
 * Money rules kept from the backend ("fail closed", never fabricate a bank account / QR / balance):
 *   - a method is shown only while its rail is really ready (RealMoneyGate open, gateway capable, settlement
 *     account configured, limits configured).  Crypto, TrueMoney withdrawal and PromptPay withdrawal have no rail
 *     in the backend, so they are hidden.
 *   - every amount that reaches a service is an exact decimal STRING (Money::of), never a float.
 *   - nothing here talks to a provider except through those services; no provider call is ever repeated.
 *   - the page shows no PIN and no daily limit, because the backend has neither.
 *
 * The class is used when config('funds_center.driver') is 'live' (the default).  Set it to 'sample' to get the
 * design sample back.  No constructor arguments: every service is resolved lazily with app(), and the sources are
 * memoised for the length of one request (the History page asks for the methods once per row).
 */
class LiveFundsCenterData extends FundsCenterData
{
    /** rail names used inside this class */
    protected const RAIL_BANK = 'bank_transfer';
    protected const RAIL_PROMPTPAY = 'promptpay';
    protected const RAIL_TRUEMONEY = 'truemoney_voucher';

    /** withdrawal statuses that mean "the money is reserved / still waiting" (WithdrawalStatus values) */
    protected const OPEN_WITHDRAWAL_STATUSES = ['pending', 'under_review', 'kyc_required', 'approved', 'processing'];

    /** UI method key -> rail, when config/funds_center.php does not say otherwise */
    protected const DEFAULT_DEPOSIT_RAILS = [
        'bank-transfer' => self::RAIL_BANK,
        'promptpay' => self::RAIL_PROMPTPAY,
        'truemoney' => self::RAIL_TRUEMONEY,
        'qr-payment' => self::RAIL_PROMPTPAY,
        'crypto' => null,
    ];

    protected const DEFAULT_DEPOSIT_ENABLED = [
        'bank-transfer' => true,
        'promptpay' => true,
        'truemoney' => true,
        'qr-payment' => false,
        'crypto' => false,
    ];

    protected const DEFAULT_WITHDRAW_RAILS = [
        'bank-transfer' => self::RAIL_BANK,
        'promptpay' => null,
        'truemoney' => null,
        'crypto' => null,
    ];

    protected const DEFAULT_WITHDRAW_ENABLED = [
        'bank-transfer' => true,
        'promptpay' => false,
        'truemoney' => false,
        'crypto' => false,
    ];

    /** @var array<string, mixed> per-request memo */
    private array $memo = [];

    private ?string $paymentError = null;

    /* ====================================================================================================
     * infrastructure
     * ==================================================================================================== */

    /** runs $load once per request for $key */
    protected function once(string $key, callable $load): mixed
    {
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $load();
        }

        return $this->memo[$key];
    }

    /** forget everything that was read (called before and after a write) */
    protected function forgetMemo(): void
    {
        $this->memo = [];
    }

    protected function cfg(string $key, mixed $default = null): mixed
    {
        return config('funds_center.' . $key, $default);
    }

    protected function authUser(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    protected function clientIp(): string
    {
        $ip = request()->ip();

        return is_string($ip) && $ip !== '' ? $ip : '0.0.0.0';
    }

    protected function userAgent(): string
    {
        return mb_substr((string) request()->userAgent(), 0, 255);
    }

    /** The Deposit & Withdrawal Center is a THB page (the ฿ symbol is part of the design). */
    protected function currency(): Currency
    {
        return Currency::tryFromCode((string) self::CURRENCY['code']) ?? Currency::THB;
    }

    /** the player's THB wallet: the primary one when there is one, otherwise the first THB wallet (same as the existing web code) */
    protected function wallet(): ?Wallet
    {
        return $this->once('wallet', function (): ?Wallet {
            $user = $this->authUser();
            if ($user === null) {
                return null;
            }
            $userId = (int) $user->getKey();
            $currency = $this->currency();

            return Wallet::query()->forUser($userId)->ofCurrency($currency)->primary()->first()
                ?? Wallet::query()->forUser($userId)->ofCurrency($currency)->first();
        });
    }

    /** @return array{ok:bool,id:?string,message:string} */
    protected function failure(string $message): array
    {
        return ['ok' => false, 'id' => null, 'message' => $message];
    }

    /** exact two-decimal text of a float that came from a validated 2-decimal input */
    protected function amountText(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    /** ฿1,000 / ฿1,000.50 for sentences */
    protected function moneyText(float $value): string
    {
        $whole = abs($value - round($value)) < 0.005;

        return self::CURRENCY['symbol'] . number_format($value, $whole ? 0 : 2);
    }

    /** a Carbon / DateTime as an ISO string in the page time zone (so the History date filter works on Bangkok days) */
    protected function iso(?DateTimeInterface $at): ?string
    {
        if ($at === null) {
            return null;
        }

        return DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone(self::TZ))->format(DATE_ATOM);
    }

    /* ====================================================================================================
     * rails - is a method really usable right now?  (mirrors DepositMethodsPageController / PublicPaymentMethodsService)
     * ==================================================================================================== */

    /** @return array{enabled:bool,rail:?string,speed:?string,eta:?string,eta_long:?string} */
    protected function depositMethodConfig(string $key): array
    {
        $cfg = (array) $this->cfg('deposit_methods.' . $key, []);
        $rail = array_key_exists('rail', $cfg) ? $cfg['rail'] : (self::DEFAULT_DEPOSIT_RAILS[$key] ?? null);
        $enabled = array_key_exists('enabled', $cfg) ? (bool) $cfg['enabled'] : (self::DEFAULT_DEPOSIT_ENABLED[$key] ?? false);
        $rail = is_string($rail) && in_array($rail, [self::RAIL_BANK, self::RAIL_PROMPTPAY, self::RAIL_TRUEMONEY], true) ? $rail : null;
        // optional display texts of the method cards ("Instant", "(1-5 min)", "1-5 minutes"); null = keep the design's text
        $text = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 40) : null;

        return [
            'enabled' => $enabled,
            'rail' => $rail,
            'speed' => $text($cfg['speed'] ?? null),
            'eta' => $text($cfg['eta'] ?? null),
            'eta_long' => $text($cfg['eta_long'] ?? null),
        ];
    }

    /** @return array{enabled:bool,rail:?string} */
    protected function withdrawMethodConfig(string $key): array
    {
        $cfg = (array) $this->cfg('withdraw_methods.' . $key, []);
        $rail = array_key_exists('rail', $cfg) ? $cfg['rail'] : (self::DEFAULT_WITHDRAW_RAILS[$key] ?? null);
        $enabled = array_key_exists('enabled', $cfg) ? (bool) $cfg['enabled'] : (self::DEFAULT_WITHDRAW_ENABLED[$key] ?? false);
        // the backend pays bank transfers only (a verified MemberBankAccount); every other rail is closed
        $rail = $rail === self::RAIL_BANK ? self::RAIL_BANK : null;

        return ['enabled' => $enabled, 'rail' => $rail];
    }

    protected function paymentMethodForRail(?string $rail): ?PaymentMethod
    {
        return match ($rail) {
            self::RAIL_BANK => PaymentMethod::BankTransfer,
            self::RAIL_PROMPTPAY => PaymentMethod::PromptPay,
            default => null,
        };
    }

    /** the operator's real settlement account for bank-transfer deposits, or null when it is not fully configured */
    protected function bankSettlement(): ?array
    {
        $bank = trim((string) config('payment.gateways.bank_transfer.settlement.bank_name', ''));
        $number = trim((string) config('payment.gateways.bank_transfer.settlement.account_number', ''));
        $name = trim((string) config('payment.gateways.bank_transfer.settlement.account_name', ''));
        if ($bank === '' || $number === '' || $name === '') {
            return null;
        }

        return [
            'bank' => $bank,
            'number' => $number,
            'name' => $name,
            'note' => trim((string) config('payment.gateways.bank_transfer.settlement.instructions', '')),
        ];
    }

    /**
     * slip matching needs at least one valid receiving account: an entry with bank, account_last_digits and name
     * (the same normalisation and the same gate as DepositMethodsPageController::receivingAccounts / ::rail)
     */
    protected function receivingAccountsConfigured(): bool
    {
        $accounts = config('slip_verification.receiving_accounts', []);
        if (! is_array($accounts)) {
            return false;
        }
        foreach ($accounts as $account) {
            if (is_array($account) && isset($account['bank'], $account['account_last_digits'], $account['name'])) {
                return true;
            }
        }

        return false;
    }

    protected function trueMoneyReady(): bool
    {
        if (! (bool) config('truemoney.enabled', false) || ! (bool) config('truemoney.acknowledged_unofficial_api', false)) {
            return false;
        }
        $mobile = trim((string) config('truemoney.merchant_mobile', ''));

        return preg_match('/\A(?:0[0-9]{9}|\+66[0-9]{9})\z/D', $mobile) === 1;
    }

    /**
     * [min, max] a player may deposit on one rail: the stricter of the rail's own limits and the limits
     * DepositService enforces (finance.deposit.min/max).  null = the backend would refuse every amount -> rail closed.
     *
     * @return array{0:float,1:float}|null
     */
    protected function depositLimits(string $rail): ?array
    {
        $financeMax = config('finance.deposit.max', '0.00');
        if (! is_numeric($financeMax) || (float) $financeMax <= 0) {
            return null; // DepositService::assertAmountWithinLimits refuses everything when max is not set
        }
        $mins = [];
        $maxs = [(float) $financeMax];
        $financeMin = config('finance.deposit.min', '0.00');
        if (is_numeric($financeMin) && (float) $financeMin > 0) {
            $mins[] = (float) $financeMin;
        }

        if ($rail === self::RAIL_TRUEMONEY) {
            $railMin = config('truemoney.min_amount');
            $railMax = config('truemoney.max_amount');
            if (! is_numeric($railMax) || (float) $railMax <= 0) {
                return null;
            }
            $maxs[] = (float) $railMax;
            if (is_numeric($railMin) && (float) $railMin > 0) {
                $mins[] = (float) $railMin;
            }
        } else {
            $railMin = config('payment.deposit.' . $rail . '.min_amount', config('payment.deposit.min', '50.00'));
            $railMax = config('payment.deposit.' . $rail . '.max_amount', config('payment.deposit.max', '500000.00'));
            if (is_numeric($railMin) && (float) $railMin > 0) {
                $mins[] = (float) $railMin;
            }
            if (is_numeric($railMax) && (float) $railMax > 0) {
                $maxs[] = (float) $railMax;
            }
        }

        $min = $mins === [] ? 1.0 : max($mins);
        $max = min($maxs);

        return $min > $max ? null : [round($min, 2), round($max, 2)];
    }

    /**
     * [min, max] of one withdrawal: the stricter of finance.withdrawal.min/max (enforced by WithdrawalService) and
     * payment.withdrawal.min/max (shown by the existing web page).  null = every amount would be refused.
     *
     * @return array{0:float,1:float}|null
     */
    protected function withdrawLimits(): ?array
    {
        $financeMax = config('finance.withdrawal.max', '0.00');
        if (! is_numeric($financeMax) || (float) $financeMax <= 0) {
            return null;
        }
        $mins = [];
        $maxs = [(float) $financeMax];
        $financeMin = config('finance.withdrawal.min', '0.00');
        if (is_numeric($financeMin) && (float) $financeMin > 0) {
            $mins[] = (float) $financeMin;
        }
        $paymentMin = config('payment.withdrawal.min');
        $paymentMax = config('payment.withdrawal.max');
        if (is_numeric($paymentMin) && (float) $paymentMin > 0) {
            $mins[] = (float) $paymentMin;
        }
        if (is_numeric($paymentMax) && (float) $paymentMax > 0) {
            $maxs[] = (float) $paymentMax;
        }

        $min = $mins === [] ? 1.0 : max($mins);
        $max = min($maxs);

        return $min > $max ? null : [round($min, 2), round($max, 2)];
    }

    protected function percent(string $configKey): float
    {
        $value = config($configKey, '0');

        return is_numeric($value) ? max(0.0, (float) $value) : 0.0;
    }

    protected function feeText(float $pct): string
    {
        return $pct > 0 ? rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.') . '% fee' : 'No fee';
    }

    protected function depositRailReady(?string $rail): bool
    {
        if ($rail === null) {
            return false;
        }

        return (bool) $this->once('deposit-rail:' . $rail, function () use ($rail): bool {
            try {
                if ($this->wallet() === null || ! app(RealMoneyGate::class)->isOpen() || $this->depositLimits($rail) === null) {
                    return false;
                }
                $gateways = app(PaymentGatewayManager::class);

                return match ($rail) {
                    self::RAIL_BANK => $gateways->isDepositCapable(PaymentMethod::BankTransfer, $this->currency())
                        && $this->bankSettlement() !== null
                        && $this->receivingAccountsConfigured(),
                    self::RAIL_PROMPTPAY => $gateways->isDepositCapable(PaymentMethod::PromptPay, $this->currency())
                        && $this->promptPayCanBeMatched(),
                    self::RAIL_TRUEMONEY => $this->trueMoneyReady(),
                    default => false,
                };
            } catch (Throwable) {
                return false; // fail closed: a broken config hides the method, it never shows a half-working one
            }
        });
    }

    /**
     * (Added.) A PromptPay deposit is credited by the bank's payment notification (the KBank / SCB webhook), which the
     * backend accepts only when the signing secret for that bank is configured.  The gateway itself is "ready" without
     * a secret (ProviderReadinessService says so on purpose), so the player could scan the code, pay real money and then
     * wait for a credit that nothing can ever match.  The center never shows a method it cannot complete, so the rail
     * stays hidden until at least one of the two secrets is set - the same pair payment_ops lists as required for
     * PromptPay (PROMPTPAY_MERCHANT_ID plus KBANK_WEBHOOK_SECRET or SCB_WEBHOOK_SECRET).
     * It cannot know whether the bank really sends notifications for the merchant account: that is a go-live test
     * (one real 1-baht payment), see the runbook.
     */
    protected function promptPayCanBeMatched(): bool
    {
        return trim((string) config('services.kbank.webhook_secret', '')) !== ''
            || trim((string) config('services.scb.webhook_secret', '')) !== '';
    }

    /**
     * (Added.) True when slips that pass every check are credited without a person (SLIP_VERIFICATION_AUTO_CREDIT).
     * Off by default: a staff member then approves each slip in the admin panel, and the texts say so.
     */
    protected function slipAutoCredit(): bool
    {
        return (bool) config('slip_verification.auto_credit', false);
    }

    /**
     * (Added.) The sample rows promise "Instant (1-5 min)" for every method.  Where this deployment does not credit
     * automatically, say what really happens instead.  A text set in funds_center.deposit_methods.<key> still wins
     * (depositMethodsSource applies it afterwards).
     *
     * @return array<string, string>
     */
    protected function serviceLevelTexts(string $rail): array
    {
        if ($rail === self::RAIL_BANK && ! $this->slipAutoCredit()) {
            return [
                'speed' => 'Reviewed',
                'eta' => '(by our team)',
                'eta_long' => 'a little while - our team checks each slip',
            ];
        }

        return [];
    }

    protected function withdrawRailReady(?string $rail): bool
    {
        if ($rail !== self::RAIL_BANK) {
            return false;
        }

        return (bool) $this->once('withdraw-rail:' . $rail, function (): bool {
            try {
                if ($this->wallet() === null || ! app(RealMoneyGate::class)->isOpen() || $this->withdrawLimits() === null) {
                    return false;
                }
                if (! (bool) config('payment.withdrawal.enabled', false)) {
                    return false;
                }
                $allowed = array_map('strval', (array) config('payment.withdrawal.allowed_methods', []));
                if (! in_array(PaymentMethod::BankTransfer->value, $allowed, true)) {
                    return false;
                }

                return app(PaymentGatewayManager::class)->isWithdrawalCapable(PaymentMethod::BankTransfer, $this->currency());
            } catch (Throwable) {
                return false;
            }
        });
    }

    /** UI method key of a stored deposit (a TrueMoney voucher deposit is booked as a bank-transfer one in the backend) */
    protected function depositUiKey(Deposit $deposit): string
    {
        $meta = is_array($deposit->metadata) ? $deposit->metadata : [];
        $voucher = (($meta['thai_rails']['provider_kind'] ?? null) === 'truemoney_voucher')
            || (($meta['payment_rail'] ?? null) === 'truemoney_voucher')
            || str_starts_with((string) ($deposit->provider_reference ?? ''), 'TMN-');
        if ($voucher) {
            return 'truemoney';
        }
        $method = $deposit->method;

        return match (true) {
            $method === PaymentMethod::BankTransfer => 'bank-transfer',
            $method === PaymentMethod::PromptPay => 'promptpay',
            $method === PaymentMethod::Crypto => 'crypto',
            $method instanceof PaymentMethod => $method->value,
            default => (string) $method,
        };
    }

    /** rail of a stored deposit (only the rails of this page are paid through it) */
    protected function depositRail(Deposit $deposit): ?string
    {
        return match ($this->depositUiKey($deposit)) {
            'bank-transfer' => self::RAIL_BANK,
            'promptpay' => self::RAIL_PROMPTPAY,
            'truemoney' => self::RAIL_TRUEMONEY,
            default => null,
        };
    }

    /* ====================================================================================================
     * 1. SOURCES  -  the real data
     * ==================================================================================================== */

    /** @return array{name:string,initials:string,tier:string,notifications:int,avatar:?string} */
    protected function user(): array
    {
        return $this->once('user', function (): array {
            $user = $this->authUser();
            $name = '';
            foreach (['name', 'username', 'email'] as $field) {
                $value = $user !== null ? trim((string) ($user->{$field} ?? '')) : '';
                if ($value !== '') {
                    $name = $value;
                    break;
                }
            }
            $parts = preg_split('/\s+/u', $name) ?: [$name];
            $initials = $name === '' ? '' : mb_strtoupper(mb_substr($parts[0], 0, 1) . (isset($parts[1]) ? mb_substr($parts[1], 0, 1) : ''));

            $tier = '';
            if ($user !== null && (bool) $this->cfg('show_tier', true)) {
                try {
                    $grade = app(AccountGradeService::class)->current($user);
                    $tier = trim((string) ($grade['grade_name'] ?? $grade['grade_key'] ?? ''));
                } catch (Throwable) {
                    $tier = ''; // the badge is decoration: never break the page for it
                }
            }

            $unread = 0;
            if ($user !== null) {
                try {
                    $unread = max(0, (int) $user->unreadNotifications()->count());
                } catch (Throwable) {
                    $unread = 0;
                }
            }

            $avatar = $user !== null ? ($user->avatar_url ?? null) : null;

            return [
                'name' => $name,
                'initials' => $initials,
                'tier' => $tier,
                'notifications' => $unread,
                'avatar' => is_string($avatar) && trim($avatar) !== '' ? trim($avatar) : null,
            ];
        });
    }

    /** @return array{available:float,pending_withdrawals:float,daily_limit:?float,daily_used:float} */
    protected function balance(): array
    {
        return $this->once('balance', function (): array {
            $wallet = $this->wallet();
            $available = $wallet !== null ? max(0.0, (float) $wallet->getAvailableBalance()) : 0.0;

            // the backend has no daily withdrawal limit: daily_limit stays null and the views hide that line
            return [
                'available' => round($available, 2),
                'pending_withdrawals' => $this->openWithdrawalTotal(),
                'daily_limit' => null,
                'daily_used' => 0.0,
            ];
        });
    }

    /** sum of the player's withdrawals that are still waiting (money reserved, not yet paid) */
    protected function openWithdrawalTotal(): float
    {
        $user = $this->authUser();
        if ($user === null) {
            return 0.0;
        }
        $sum = Withdrawal::query()
            ->where('user_id', $user->getKey())
            ->whereIn('status', self::OPEN_WITHDRAWAL_STATUSES)
            ->sum('amount');

        return round((float) $sum, 2);
    }

    protected function slipMaxAgeMinutes(): int
    {
        return max(1, (int) config('slip_verification.max_age_minutes', 30));
    }

    protected function qrExpiryMinutes(): int
    {
        return max(1, min(60, (int) config('payment.gateways.promptpay.qr_expiry_minutes', 15)));
    }

    /**
     * Deposit methods that are really usable right now (see depositRailReady).  The sample rows give the look
     * (icons, labels); every number and every claim in the texts is replaced with what the backend does.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function depositMethodsSource(): array
    {
        if (array_key_exists('deposit-methods', $this->memo)) {
            return $this->memo['deposit-methods'];
        }

        $rows = [];
        foreach (parent::depositMethodsSource() as $template) {
            $key = (string) $template['key'];
            $cfg = $this->depositMethodConfig($key);
            if (! $cfg['enabled'] || $cfg['rail'] === null || ! $this->depositRailReady($cfg['rail'])) {
                continue;
            }
            $limits = $this->depositLimits($cfg['rail']);
            if ($limits === null) {
                continue;
            }
            $pct = $this->percent('finance.deposit.fee_percentage');
            $row = array_merge($template, [
                'rail' => $cfg['rail'],
                'min' => $limits[0],
                'max' => $limits[1],
                'fee_pct' => $pct,
                'fee_flat' => 0,
                'fee_label' => $this->feeText($pct),
            ]);
            foreach ($this->serviceLevelTexts($cfg['rail']) as $field => $text) {
                $row[$field] = $text; // what this deployment really does (the sample's "Instant (1-5 min)" is not always true)
            }
            foreach (['speed', 'eta', 'eta_long'] as $field) {
                if ($cfg[$field] !== null) {
                    $row[$field] = $cfg[$field];
                }
            }
            $rows[] = array_merge($row, match ($cfg['rail']) {
                self::RAIL_BANK => $this->bankTransferTexts($limits, $pct),
                self::RAIL_PROMPTPAY => $this->promptPayTexts($limits, $pct),
                default => $this->trueMoneyTexts($limits, $pct),
            });
        }

        return $this->memo['deposit-methods'] = $rows;
    }

    /** @param array{0:float,1:float} $limits */
    protected function bankTransferTexts(array $limits, float $pct): array
    {
        $age = $this->slipMaxAgeMinutes();
        $auto = $this->slipAutoCredit(); // (Added.) the wording follows what really happens: automatic credit or a person's check

        return [
            'proof' => 'slip',
            'tagline' => 'Transfer from any Thai bank app, ATM or internet banking, then upload your slip.',
            'steps' => [
                ['t' => 'Choose your amount', 'd' => 'Pick a quick amount or type your own. The minimum deposit is ' . $this->moneyText($limits[0]) . '.'],
                ['t' => 'Transfer to our account', 'd' => 'Use the bank details shown on the payment page and transfer the exact amount.'],
                ['t' => 'Upload your slip', 'd' => $auto
                    ? 'Attach a clear JPG or PNG of the transfer slip so it can be verified automatically.'
                    : 'Attach a clear JPG or PNG of the transfer slip so our team can verify it.'],
                ['t' => 'Balance updated', 'd' => $auto
                    ? 'Your balance is credited as soon as the transfer is verified.'
                    : 'Your balance is credited once our team has verified the transfer.'],
            ],
            'tips' => [
                'Transfer from a bank account in your own name.',
                'Transfer the exact amount shown, including the satang, so it can be matched.',
                'Upload the slip within ' . $age . ' minutes of the transfer - older slips are not accepted. Keep it until the deposit shows as Completed.',
            ],
            'faq' => [
                ['q' => 'How long does a bank transfer take?', 'a' => $auto
                    ? 'Most transfers are verified within a few minutes after you upload the slip. Outside bank service hours it can take a little longer.'
                    : 'Our team checks every slip by hand, so this takes longer than an automatic payment. You can follow the status in Transaction History.'],
                ['q' => 'Can I transfer from a different person’s account?', 'a' => 'Please use an account in your own name. A transfer that cannot be matched to you is held for a manual check.'],
                ['q' => 'I transferred but my balance has not changed.', 'a' => $auto
                    ? 'Check Transaction History for the status. If it is still Pending after 15 minutes, contact Support with your slip.'
                    : 'Check Transaction History for the status. Slips are checked by our team, so it can take a while - if it stays Pending for a long time, contact Support with your slip.'],
            ],
        ];
    }

    /** @param array{0:float,1:float} $limits */
    protected function promptPayTexts(array $limits, float $pct): array
    {
        return [
            'proof' => 'optional',
            'tagline' => 'Scan a one-time PromptPay QR code with any Thai banking app - credited automatically.',
            'steps' => [
                ['t' => 'Choose your amount', 'd' => 'Pick a quick amount or type your own. The minimum deposit is ' . $this->moneyText($limits[0]) . '.'],
                ['t' => 'Scan the QR code', 'd' => 'Open your banking app, choose Scan and point it at the QR on the payment page.'],
                ['t' => 'Confirm the payment', 'd' => 'The amount is filled in for you - check the name and the amount, then confirm.'],
                ['t' => 'Balance updated', 'd' => 'Your balance is credited automatically once the payment is matched.'],
            ],
            'tips' => [
                'Every QR code is made for one payment and expires after ' . $this->qrExpiryMinutes() . ' minutes.',
                'Do not change the amount in your banking app - a different amount cannot be matched.',
                'You only need to upload a slip if your balance has not changed after a few minutes.',
            ],
            'faq' => [
                ['q' => 'What is the maximum PromptPay deposit?', 'a' => 'You can deposit up to ' . $this->moneyText($limits[1]) . ' per transaction. Your own bank may apply a lower limit.'],
                ['q' => 'My QR code expired.', 'a' => 'Go back, choose the amount again and a fresh QR code is created. Never pay an expired code.'],
                ['q' => 'Do I need to upload a slip?', 'a' => 'Not normally. The payment is matched automatically; the slip is only needed if the deposit stays pending.'],
            ],
        ];
    }

    /** @param array{0:float,1:float} $limits */
    protected function trueMoneyTexts(array $limits, float $pct): array
    {
        $tips = [
            'The value of the voucher decides how much is credited - create it for the amount you want to deposit.',
            'A voucher worth less than ' . $this->moneyText($limits[0]) . ' or more than ' . $this->moneyText($limits[1]) . ' is not accepted.',
            'Each voucher link works once. Never share it with anyone else.',
        ];
        $dailyCount = config('truemoney.per_user_daily_count');
        $dailyAmount = config('truemoney.per_user_daily_amount');
        if (is_numeric($dailyCount) && (int) $dailyCount > 0 && is_numeric($dailyAmount) && (float) $dailyAmount > 0) {
            $tips[] = 'Daily limit: up to ' . (int) $dailyCount . ' vouchers and ' . $this->moneyText((float) $dailyAmount) . ' per day.';
        }

        return [
            'proof' => 'voucher',
            'tagline' => 'Create a TrueMoney gift voucher and paste its link - it is redeemed and credited automatically.',
            'steps' => [
                ['t' => 'Choose your amount', 'd' => 'Pick a quick amount or type your own. The minimum deposit is ' . $this->moneyText($limits[0]) . '.'],
                ['t' => 'Create a gift voucher', 'd' => 'In TrueMoney Wallet open Gift Voucher, create a voucher for that amount and copy its link.'],
                ['t' => 'Paste the voucher link', 'd' => 'Paste the link on the payment page and press Submit.'],
                ['t' => 'Balance updated', 'd' => 'The voucher is redeemed and its value is added to your balance.'],
            ],
            'tips' => $tips,
            'faq' => [
                ['q' => 'Is there a fee for TrueMoney deposits?', 'a' => $pct > 0
                    ? 'A fee of ' . rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.') . '% is taken from the voucher value. TrueMoney may charge its own fee as well.'
                    : 'We do not charge a fee. TrueMoney may charge its own fee depending on your wallet type.'],
                ['q' => 'What if the voucher is wrong or was already used?', 'a' => 'It is rejected and nothing is added to your balance. Create a new voucher and try again.'],
                ['q' => 'How much is credited?', 'a' => 'The value of the voucher you paste, whatever amount you typed on the first page.'],
            ],
        ];
    }

    /**
     * Where the player pays - only the operator's REAL settlement account is ever shown here (hub preview).
     * PromptPay / TrueMoney have no fixed destination: their QR / voucher is created per deposit, so no preview.
     *
     * @return array{rows: array<int, array{label:string,value:string}>, copy?: string}
     */
    protected function paymentDetailsSource(string $method, float $amount, string $reference): array
    {
        if ($method !== 'bank-transfer') {
            return ['rows' => []];
        }
        $settlement = $this->bankSettlement();
        if ($settlement === null) {
            return ['rows' => []];
        }

        return [
            'rows' => [
                ['label' => 'Bank', 'value' => $settlement['bank']],
                ['label' => 'Account Number', 'value' => $settlement['number']],
                ['label' => 'Account Name', 'value' => $settlement['name']],
            ],
            'copy' => preg_replace('/\D+/', '', $settlement['number']) ?? '',
        ];
    }

    /** the backend has no crypto deposit rail */
    protected function cryptoSource(): array
    {
        return [];
    }

    /** @return array<string, string> bank code => bank name (config first, the ThaiBankCode enum as the fallback) */
    protected function bankMap(): array
    {
        return $this->once('bank-map', function (): array {
            $map = [];
            foreach ((array) config('rewards.bank_accounts.supported_banks', []) as $code => $name) {
                if (is_string($name) && trim($name) !== '') {
                    $map[strtoupper(trim((string) $code))] = trim($name);
                }
            }
            if ($map === []) {
                foreach (ThaiBankCode::cases() as $case) {
                    $map[$case->value] = $case->label();
                }
            }

            return $map;
        });
    }

    /** display name of a stored bank code (or of a name that was stored instead of a code) */
    protected function bankName(string $codeOrName): string
    {
        $value = trim($codeOrName);
        if ($value === '') {
            return '';
        }
        $map = $this->bankMap();
        if (isset($map[strtoupper($value)])) {
            return $map[strtoupper($value)];
        }
        $enum = ThaiBankCode::resolve($value);

        return $enum !== null ? $enum->label() : $value;
    }

    /** bank code for a bank NAME picked in the form (null when the bank is not offered) */
    protected function bankCodeForName(string $name): ?string
    {
        $needle = mb_strtolower(trim($name));
        if ($needle === '') {
            return null;
        }
        foreach ($this->bankMap() as $code => $label) {
            if (mb_strtolower($label) === $needle || mb_strtolower((string) $code) === $needle) {
                return (string) $code;
            }
        }

        return null;
    }

    /**
     * Withdrawal methods that are really usable (bank transfer to a verified account; the backend pays no other rail).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function withdrawMethodsSource(): array
    {
        if (array_key_exists('withdraw-methods', $this->memo)) {
            return $this->memo['withdraw-methods'];
        }

        $rows = [];
        foreach (parent::withdrawMethodsSource() as $template) {
            $key = (string) $template['key'];
            $cfg = $this->withdrawMethodConfig($key);
            if (! $cfg['enabled'] || $cfg['rail'] === null || ! $this->withdrawRailReady($cfg['rail'])) {
                continue;
            }
            $limits = $this->withdrawLimits();
            if ($limits === null) {
                continue;
            }
            $pct = $this->percent('finance.withdrawal.fee_percentage');
            $hours = max(1, (int) config('payment.withdrawal.processing_hours', 24));
            $minDigits = max(1, (int) config('rewards.bank_accounts.account_number_min_digits', 6));

            $fields = [];
            foreach ((array) $template['fields'] as $field) {
                if (($field['name'] ?? '') === 'account_number') {
                    $field['placeholder'] = 'Digits only';
                    $field['pattern'] = '[0-9\- ]{' . $minDigits . ',30}';
                }
                $fields[] = $field;
            }

            $rows[] = array_merge($template, [
                'rail' => $cfg['rail'],
                'min' => $limits[0],
                'max' => $limits[1],
                'fee_pct' => $pct,
                'fee_flat' => 0,
                'fee_label' => $this->feeText($pct),
                'time' => 'Up to ' . $hours . ' hrs',
                'time_long' => 'Up to ' . $hours . ' hours',
                'note' => 'Paid to a verified Thai bank account in your own name.',
                'fields' => $fields,
            ]);
        }

        return $this->memo['withdraw-methods'] = $rows;
    }

    /**
     * The player's saved payout accounts.  Only verified accounts can be paid; accounts that are waiting for
     * verification are listed with status "review"; rejected / disabled ones are not offered.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function bankAccountsSource(): array
    {
        return $this->once('bank-accounts', function (): array {
            $user = $this->authUser();
            if ($user === null) {
                return [];
            }
            $rows = [];
            foreach ($this->memberBankAccounts($user) as $account) {
                $status = $account->status;
                $ui = match (true) {
                    $status === BankAccountStatus::Verified => 'verified',
                    $status === BankAccountStatus::PendingVerification => 'review',
                    default => null,
                };
                if ($ui === null) {
                    continue;
                }
                $rows[] = [
                    'id' => (string) $account->getKey(),
                    'method' => 'bank-transfer',
                    'title' => $this->bankName((string) $account->bank_code),
                    'number' => (string) $account->masked_number,
                    'name' => (string) $account->account_name,
                    'default' => (bool) $account->is_default,
                    'status' => $ui,
                ];
            }

            return $rows;
        });
    }

    /** @return iterable<int, MemberBankAccount> */
    protected function memberBankAccounts(User $user): iterable
    {
        return app(MemberBankAccountService::class)->listForMember($user);
    }

    /** @return array<int, string> banks offered when an account is added */
    protected function banksSource(): array
    {
        return array_values($this->bankMap());
    }

    /**
     * The player's deposits and withdrawals (a bounded window, newest first).  History rows carry the real
     * reference number as their id; the same number is what the player quotes to Support.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function transactionsSource(): array
    {
        return $this->once('transactions', function (): array {
            $user = $this->authUser();
            if ($user === null) {
                return [];
            }
            $userId = (int) $user->getKey();
            $window = max(10, min(2000, (int) $this->cfg('history.window', 500)));

            $rows = [];
            foreach ($this->recentDeposits($userId, $window) as $deposit) {
                $rows[] = $this->depositRow($deposit);
            }
            foreach ($this->recentWithdrawals($userId, $window) as $withdrawal) {
                $rows[] = $this->withdrawalRow($withdrawal);
            }
            // every "at" is in the page time zone, so comparing the ISO strings sorts by time
            usort($rows, static fn (array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);

            return $rows;
        });
    }

    /** @return iterable<int, Deposit> */
    protected function recentDeposits(int $userId, int $limit): iterable
    {
        return Deposit::query()->where('user_id', $userId)->orderByDesc('id')->limit($limit)->get();
    }

    /** @return iterable<int, Withdrawal> */
    protected function recentWithdrawals(int $userId, int $limit): iterable
    {
        return Withdrawal::query()->where('user_id', $userId)->orderByDesc('id')->limit($limit)->get();
    }

    protected function findDeposit(string $reference): ?Deposit
    {
        $user = $this->authUser();
        $reference = trim($reference);
        if ($user === null || $reference === '' || mb_strlen($reference) > 64) {
            return null;
        }

        return Deposit::query()->where('user_id', $user->getKey())->where('reference_number', $reference)->first();
    }

    protected function findWithdrawal(string $reference): ?Withdrawal
    {
        $user = $this->authUser();
        $reference = trim($reference);
        if ($user === null || $reference === '' || mb_strlen($reference) > 64) {
            return null;
        }

        return Withdrawal::query()->where('user_id', $user->getKey())->where('reference_number', $reference)->first();
    }

    /** DepositStatus -> the six statuses the pages know (completed|pending|processing|failed|rejected|cancelled) */
    protected function depositUiStatus(mixed $status): string
    {
        $value = $status instanceof DepositStatus ? $status->value : (string) $status;

        return match ($value) {
            'confirmed' => 'completed',
            'approved', 'processing' => 'processing',
            'rejected' => 'rejected',
            'failed' => 'failed',
            'cancelled', 'refunded' => 'cancelled',
            default => 'pending',
        };
    }

    /** WithdrawalStatus -> the six statuses the pages know (a withdrawal on hold for KYC / review counts as pending) */
    protected function withdrawalUiStatus(mixed $status): string
    {
        $value = $status instanceof WithdrawalStatus ? $status->value : (string) $status;

        return match ($value) {
            'completed' => 'completed',
            'approved', 'processing' => 'processing',
            'rejected' => 'rejected',
            'failed' => 'failed',
            'cancelled' => 'cancelled',
            default => 'pending',
        };
    }

    protected function withdrawalUiKey(Withdrawal $withdrawal): string
    {
        $method = $withdrawal->method;

        return match (true) {
            $method === PaymentMethod::BankTransfer => 'bank-transfer',
            $method === PaymentMethod::PromptPay => 'promptpay',
            $method === PaymentMethod::Crypto => 'crypto',
            $method instanceof PaymentMethod => $method->value,
            default => (string) $method,
        };
    }

    /** @return array<string, mixed> */
    protected function depositRow(Deposit $deposit): array
    {
        $key = $this->depositUiKey($deposit);
        $status = $this->depositUiStatus($deposit->status);
        $created = $this->iso($deposit->created_at) ?? (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->format(DATE_ATOM);

        return [
            'id' => (string) $deposit->reference_number,
            'at' => $created,
            'type' => 'deposit',
            'method' => $key,
            'amount' => round((float) $deposit->amount, 2),
            'fee' => round((float) $deposit->fee, 2),
            'status' => $status,
            'reference' => (string) $deposit->reference_number,
            'account' => $this->depositAccountText($deposit, $key),
            'note' => $this->depositNote($status),
            // real moments for the timeline (null = the backend did not record it)
            '_times' => [
                'created' => $created,
                'done' => $this->iso($deposit->confirmed_at),
                'failed' => $this->iso($deposit->failed_at),
            ],
        ];
    }

    /** @return array<string, mixed> */
    protected function withdrawalRow(Withdrawal $withdrawal): array
    {
        $status = $this->withdrawalUiStatus($withdrawal->status);
        $created = $this->iso($withdrawal->requested_at ?? $withdrawal->created_at)
            ?? (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->format(DATE_ATOM);

        return [
            'id' => (string) $withdrawal->reference_number,
            'at' => $created,
            'type' => 'withdraw',
            'method' => $this->withdrawalUiKey($withdrawal),
            'amount' => round((float) $withdrawal->amount, 2),
            'fee' => round((float) $withdrawal->fee, 2),
            'status' => $status,
            'reference' => (string) $withdrawal->reference_number,
            'account' => $this->withdrawalAccountText($withdrawal),
            'note' => $this->withdrawalNote($withdrawal, $status),
            '_times' => [
                'created' => $created,
                'reviewed' => $this->iso($withdrawal->reviewed_at),
                'approved' => $this->iso($withdrawal->approved_at),
                'done' => $this->iso($withdrawal->completed_at),
                'failed' => $this->iso($withdrawal->rejected_at),
            ],
        ];
    }

    /** where the money went / came from, in words that never include a full account number */
    protected function depositAccountText(Deposit $deposit, string $key): string
    {
        $meta = is_array($deposit->metadata) ? $deposit->metadata : [];

        return match ($key) {
            'bank-transfer' => (function (): string {
                $settlement = $this->bankSettlement();
                if ($settlement === null) {
                    return 'Bank transfer';
                }
                $digits = preg_replace('/\D+/', '', $settlement['number']) ?? '';

                return $settlement['bank'] . ($digits !== '' ? ' · ••••' . substr($digits, -4) : '');
            })(),
            'promptpay' => 'PromptPay QR',
            'truemoney' => 'TrueMoney voucher' . (is_string($meta['thai_rails']['voucher_last4'] ?? null) && $meta['thai_rails']['voucher_last4'] !== ''
                ? ' · …' . $meta['thai_rails']['voucher_last4'] : ''),
            default => FundsView::title($key),
        };
    }

    protected function withdrawalAccountText(Withdrawal $withdrawal): string
    {
        $payout = is_array($withdrawal->payout_details) ? $withdrawal->payout_details : [];
        $bank = $this->bankName((string) ($payout['bank_code'] ?? $payout['bank_name'] ?? ''));
        $last4 = (string) ($payout['account_last4'] ?? '');
        if ($last4 === '' && isset($payout['account_number'])) {
            $last4 = substr(preg_replace('/\D+/', '', (string) $payout['account_number']) ?? '', -4);
        }
        $text = trim($bank . ($last4 !== '' ? ' · ••••' . $last4 : ''), ' ·');

        return $text !== '' ? $text : 'Bank transfer';
    }

    /** status notes are generic on purpose: internal rejection / failure reasons are not shown to players (as in the V1 API) */
    protected function depositNote(string $status): ?string
    {
        return match ($status) {
            'pending' => 'Waiting for your payment or slip.',
            'processing' => 'Your payment was received and is being verified.',
            'failed' => 'The payment could not be completed.',
            'rejected' => 'This deposit was not accepted. Contact Support if you already paid.',
            'cancelled' => 'This deposit was cancelled.',
            default => null,
        };
    }

    protected function withdrawalNote(Withdrawal $withdrawal, string $status): ?string
    {
        if ($withdrawal->status === WithdrawalStatus::KycRequired) {
            return 'Identity verification is needed before this withdrawal can be reviewed. Contact Support for help.';
        }

        return match ($status) {
            'pending' => 'Your request was received and is waiting for review.',
            'processing' => 'Your withdrawal was approved and is being sent to your bank.',
            'failed' => 'The payout could not be completed. Contact Support.',
            'rejected' => 'This withdrawal request was rejected. Contact Support if you need help.',
            'cancelled' => 'This request was cancelled.',
            default => null,
        };
    }

    /**
     * Real totals per status, straight from the database (the list itself is a bounded window).
     *
     * @return array{deposits: array<string, array{count:int,sum:float}>, withdrawals: array<string, array{count:int,sum:float}>}
     */
    protected function statusTotals(): array
    {
        return $this->once('status-totals', function (): array {
            $user = $this->authUser();
            if ($user === null) {
                return ['deposits' => [], 'withdrawals' => []];
            }
            $userId = (int) $user->getKey();

            return [
                'deposits' => $this->groupTotals(Deposit::query()->where('user_id', $userId)),
                'withdrawals' => $this->groupTotals(Withdrawal::query()->where('user_id', $userId)),
            ];
        });
    }

    /** @return array<string, array{count:int,sum:float}> */
    protected function groupTotals(\Illuminate\Database\Eloquent\Builder $query): array
    {
        $out = [];
        $rows = $query->selectRaw('status, COUNT(*) as aggregate_count, SUM(amount) as aggregate_sum')->groupBy('status')->toBase()->get();
        foreach ($rows as $row) {
            $out[(string) $row->status] = ['count' => (int) $row->aggregate_count, 'sum' => round((float) $row->aggregate_sum, 2)];
        }

        return $out;
    }

    /** the History row without the internal "_times" bookkeeping */
    protected function txView(array $t): array
    {
        $row = parent::txView($t);
        unset($row['_times']);

        return $row;
    }

    /**
     * The status timeline of a real transaction.  Every time shown is a moment the backend actually recorded;
     * a step without a recorded moment simply shows no time (the sample's made-up offsets are not used).
     *
     * state: done | current | todo | failed
     *
     * @return array<int, array{label:string,text:string,at:?string,state:string}>
     */
    protected function timeline(array $t): array
    {
        $times = is_array($t['_times'] ?? null) ? $t['_times'] : [];
        $status = (string) $t['status'];
        $bad = in_array($status, ['failed', 'rejected', 'cancelled'], true);
        $dep = $t['type'] === 'deposit';

        if ($dep) {
            $steps = [
                ['Deposit created', 'Your deposit request was created.', $times['created'] ?? null],
                ['Payment received', 'Your payment or slip was received.', null],
                ['Verification', 'We are matching your payment with your request.', null],
                ['Balance credited', 'The amount was added to your balance.', $times['done'] ?? null],
            ];
            // how many steps are finished (a pending deposit is still waiting for the payment itself)
            $done = match ($status) {
                'completed' => 4,
                'processing' => 2,
                'rejected' => 2,
                default => 1, // pending, failed, cancelled
            };
        } else {
            $steps = [
                ['Request submitted', 'Your withdrawal request was received.', $times['created'] ?? null],
                ['Under review', 'Our team checks the request and your account details.', $times['reviewed'] ?? null],
                ['Sent to your account', 'The payout was approved and is on its way.', $times['approved'] ?? null],
                ['Completed', 'The money arrived in your account.', $times['done'] ?? null],
            ];
            $done = match ($status) {
                'completed' => 4,
                'processing', 'failed' => 2, // a failed payout failed after it was approved
                default => 1, // pending, rejected, cancelled
            };
        }

        $out = [];
        foreach ($steps as $i => [$label, $text, $at]) {
            if ($i < $done) {
                $state = 'done';
            } elseif ($i === $done) {
                $state = $bad ? 'failed' : 'current';
            } else {
                $state = 'todo';
            }
            if ($state === 'failed') {
                $label = $status === 'cancelled' ? 'Cancelled' : ($status === 'rejected' ? 'Rejected' : 'Failed');
                $text = (string) ($t['note'] ?? 'This transaction could not be completed.');
                $at = $times['failed'] ?? $times['created'] ?? null;
            }
            $out[] = ['label' => $label, 'text' => $text, 'at' => in_array($state, ['done', 'failed'], true) ? $at : null, 'state' => $state];
            if ($state === 'failed') {
                break;
            }
        }

        return $out;
    }

    /**
     * A bank-transfer or PromptPay deposit that is still waiting for its payment can be continued from its own
     * payment page (to pay, or to upload the slip later).  Any other deposit has nothing left to do there.
     */
    protected function resumeHref(Deposit $deposit, string $uiStatus): ?string
    {
        if ($uiStatus !== 'pending') {
            return null;
        }
        $rail = $this->depositRail($deposit);
        if ($rail !== self::RAIL_BANK && $rail !== self::RAIL_PROMPTPAY) {
            return null;
        }
        $url = FundsView::url('player.funds.deposit.payment', '', ['ref' => (string) $deposit->reference_number]);

        return $url !== '' ? $url : null;
    }

    /** the History list: same page as the sample, with the KPI numbers taken from the real totals */
    public function history(array $filters, int $page): array
    {
        $out = parent::history($filters, $page);
        $totals = $this->statusTotals();
        $count = static fn (array $bucket, array $statuses): int => array_sum(array_map(static fn (string $s): int => (int) ($bucket[$s]['count'] ?? 0), $statuses));

        $out['kpis'] = [
            'deposited' => (float) ($totals['deposits']['confirmed']['sum'] ?? 0.0),
            'withdrawn' => (float) ($totals['withdrawals']['completed']['sum'] ?? 0.0),
            'pending' => $count($totals['deposits'], ['pending', 'approved', 'processing'])
                + $count($totals['withdrawals'], ['pending', 'under_review', 'kyc_required', 'approved', 'processing']),
            'failed' => $count($totals['deposits'], ['rejected', 'failed', 'cancelled', 'refunded'])
                + $count($totals['withdrawals'], ['rejected', 'failed', 'cancelled']),
            'count' => array_sum(array_column($totals['deposits'], 'count')) + array_sum(array_column($totals['withdrawals'], 'count')),
        ];

        return $out;
    }

    /** One transaction by its reference number - found with one direct query, so an old one outside the list window still opens. */
    public function transaction(string $id): ?array
    {
        $deposit = $this->findDeposit($id);
        if ($deposit !== null) {
            $row = $this->depositRow($deposit);

            return $this->txView($row) + ['timeline' => $this->timeline($row), 'resume_href' => $this->resumeHref($deposit, (string) $row['status'])];
        }
        $withdrawal = $this->findWithdrawal($id);
        if ($withdrawal !== null) {
            $row = $this->withdrawalRow($withdrawal);

            return $this->txView($row) + ['timeline' => $this->timeline($row)];
        }

        return null;
    }

    /* ====================================================================================================
     * texts of the Information and Support pages
     * ==================================================================================================== */

    protected function infoSource(): array
    {
        $src = parent::infoSource();
        $hours = max(1, (int) config('payment.withdrawal.processing_hours', 24));
        $labels = array_column($this->depositMethodsSource(), 'label');
        $feeDeposit = $this->percent('finance.deposit.fee_percentage');
        $feeWithdraw = $this->percent('finance.withdrawal.fee_percentage');

        $src['rules'] = [
            'Pay from an account in your own name.',
            'Transfer the exact amount shown on the payment page, including satang.',
            'Withdrawals are paid only to a bank account in your own name that has been verified.',
            'Upload a bank slip within ' . $this->slipMaxAgeMinutes() . ' minutes of the transfer.',
            'Deposits are credited after the payment is verified; withdrawals are reviewed before they are sent.',
        ];
        $src['notices'] = [
            $src['notices'][0],
            ['icon' => 'i-clock', 'title' => 'Processing hours', 'text' => 'Deposits are processed 24/7. Withdrawals are reviewed first and then paid, usually within ' . $hours . ' hours; large amounts may need identity verification.'],
            $src['notices'][2],
        ];
        $src['faq'] = [
            ['q' => 'How long does a deposit take?', 'a' => ($labels === [] ? 'Deposits are not open at the moment.' : implode(', ', $labels) . ' deposits are normally credited within a few minutes after the payment is verified.')],
            ['q' => 'How long does a withdrawal take?', 'a' => 'Withdrawals are reviewed first and then paid, usually within ' . $hours . ' hours.'],
            ['q' => 'Are there any fees?', 'a' => $feeDeposit > 0 || $feeWithdraw > 0
                ? 'Deposits: ' . $this->feeText($feeDeposit) . '. Withdrawals: ' . $this->feeText($feeWithdraw) . '. Your bank or wallet provider may add their own charges.'
                : 'We charge no fees for deposits or withdrawals. Your bank or wallet provider may add their own charges.'],
            ['q' => 'Why was my withdrawal rejected?', 'a' => 'Open the transaction in History to see its status. The most common reasons are a bank account that is not verified yet or whose name does not match your registered name. Contact Support if you need help.'],
            $src['faq'][5],
        ];

        return $src;
    }

    /** @return array<string, mixed> */
    protected function supportContact(): array
    {
        try {
            return app(PublicSupportService::class)->contact();
        } catch (Throwable) {
            return [];
        }
    }

    /** Support channels come from the operator's real contact settings; nothing is invented. */
    protected function supportSource(): array
    {
        $src = parent::supportSource();
        $contact = $this->supportContact();
        $hours = is_string($contact['hours'] ?? null) ? trim($contact['hours']) : '';
        $channels = [];

        $routeUrl = is_string($contact['route_url'] ?? null) ? trim($contact['route_url']) : '';
        if ($routeUrl !== '') {
            $channels[] = ['key' => 'chat', 'icon' => 'fp-chat', 'label' => 'Support Center', 'value' => 'Open a request and follow the replies', 'hours' => $hours, 'cta' => 'Open support', 'href' => $routeUrl, 'primary' => true];
        }
        $email = is_string($contact['email'] ?? null) ? trim($contact['email']) : '';
        if ($email !== '') {
            $channels[] = ['key' => 'email', 'icon' => 'fp-mail', 'label' => 'Email', 'value' => $email, 'hours' => $hours, 'cta' => 'Send email', 'href' => 'mailto:' . $email];
        }
        $phone = is_string($contact['phone'] ?? null) ? trim($contact['phone']) : '';
        if ($phone !== '') {
            $channels[] = ['key' => 'phone', 'icon' => 'fp-phone', 'label' => 'Phone', 'value' => $phone, 'hours' => $hours, 'cta' => 'Call us', 'href' => 'tel:' . (preg_replace('/[^0-9+]/', '', $phone) ?? '')];
        }

        $src['channels'] = $channels;
        $src['online'] = $channels !== [];
        $src['attachments'] = false; // support messages have no attachment in the backend
        $src['tx_placeholder'] = 'e.g. DP-' . date('Ymd') . '-1A2B3C4D5E6F';
        $src['tips'][0] = 'Never share your password or one-time codes - support will never ask for them.';

        return $src;
    }

    /* ====================================================================================================
     * 2b. PAGES  -  live overrides (limits, quick amounts and texts come from the backend, nothing is invented)
     * ==================================================================================================== */

    /** slip image types the backend accepts (VerifySlipRequest: jpg, jpeg, png) - used by the upload box */
    public static function slipAccept(): string
    {
        $configured = function_exists('config') ? config('funds_center.slip.accept') : null;

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : 'image/jpeg,image/png';
    }

    /** the same list as a Laravel "mimes:" rule - used by the controller validation */
    public static function slipMimes(): string
    {
        $configured = function_exists('config') ? config('funds_center.slip.mimes') : null;

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : 'jpg,jpeg,png';
    }

    /** "JPG or PNG" - the slip types written for the upload box, taken from the same list the validation uses */
    public static function slipTypesText(): string
    {
        $names = [];
        foreach (explode(',', static::slipMimes()) as $extension) {
            $extension = strtolower(trim($extension));
            if ($extension === '') {
                continue;
            }
            $label = match ($extension) {
                'jpg', 'jpeg' => 'JPG',
                'png' => 'PNG',
                'webp' => 'WEBP',
                'pdf' => 'PDF',
                default => strtoupper($extension),
            };
            if (! in_array($label, $names, true)) {
                $names[] = $label;
            }
        }
        if ($names === []) {
            return 'JPG or PNG';
        }
        if (count($names) === 1) {
            return $names[0];
        }
        $last = array_pop($names);

        return implode(', ', $names) . ' or ' . $last;
    }

    /** the "sent at" and "sender last 4 digits" boxes of the slip form: off unless funds_center.slip.show_extra_fields is true */
    public static function slipExtraFields(): bool
    {
        return function_exists('config') && (bool) config('funds_center.slip.show_extra_fields', false);
    }

    /** the backend has no withdrawal PIN: the PIN box is not shown and nothing is asked */
    public function requiresWithdrawalPin(): bool
    {
        return false;
    }

    /** bank transfer and PromptPay create a real deposit first; the TrueMoney voucher page is stateless */
    public function startsStoredDeposit(string $method): bool
    {
        return in_array($this->depositMethodConfig($method)['rail'], [self::RAIL_BANK, self::RAIL_PROMPTPAY], true);
    }

    /** an int when the number is whole, otherwise a float with two decimals (so the pages print 1000, not 1000.0) */
    protected function numberOut(float $value): int|float
    {
        $rounded = round($value, 2);

        return abs($rounded - round($rounded)) < 0.005 ? (int) round($rounded) : $rounded;
    }

    /**
     * The sample's quick amounts that fit inside [min, max].  When none fits, the two limits themselves are offered.
     *
     * @param  array<int, int|float>  $chips
     * @return array<int, int|float>
     */
    protected function chipsWithin(array $chips, float $min, float $max): array
    {
        $out = [];
        foreach ($chips as $chip) {
            $value = (float) $chip;
            if ($value >= $min && $value <= $max) {
                $out[] = $this->numberOut($value);
            }
        }
        if ($out === [] && $max >= $min) {
            $out = array_values(array_unique([$this->numberOut($min), $this->numberOut($max)]));
        }

        return $out;
    }

    protected function clampAmount(float $amount, float $min, float $max): float
    {
        return max($min, min($amount, $max));
    }

    /** "2%" / "none" for a sentence */
    protected function pctText(float $pct): string
    {
        return $pct > 0 ? rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.') . '%' : 'none';
    }

    /** lowest minimum / highest maximum over a list of method rows (null when the list is empty) */
    protected function limitSpan(array $methods): ?array
    {
        if ($methods === []) {
            return null;
        }
        $mins = array_map(static fn (array $m): float => (float) $m['min'], $methods);
        $maxs = array_map(static fn (array $m): float => (float) $m['max'], $methods);

        return [min($mins), max($maxs)];
    }

    /** the hub: the sample's structure, with the real selection, quick amounts, accounts and information line */
    public function hub(): array
    {
        $out = parent::hub();
        $dep = $this->depositMethodsSource();
        $wd = $this->withdrawMethodsSource();

        // deposit: bank transfer when it is open, otherwise the first open method
        $depSel = $this->find($dep, 'bank-transfer') ?? ($dep[0] ?? null);
        $out['deposit']['selected'] = $depSel['key'] ?? '';
        if ($depSel !== null) {
            $out['deposit']['quick_amounts'] = $this->chipsWithin([100, 300, 500, 1000], (float) $depSel['min'], (float) $depSel['max']);
            $out['deposit']['default_amount'] = $this->numberOut($this->clampAmount(1000.0, (float) $depSel['min'], (float) $depSel['max']));
        } else {
            $out['deposit']['quick_amounts'] = [];
            $out['deposit']['default_amount'] = null;
        }

        // withdrawal: the first open method (bank transfer is the only one the backend pays)
        $wdSel = $wd[0] ?? null;
        $out['withdraw']['selected'] = $wdSel['key'] ?? '';
        if ($wdSel !== null) {
            $out['withdraw']['quick_amounts'] = $this->chipsWithin([500, 1000, 5000, 10000], (float) $wdSel['min'], (float) $wdSel['max']);
            $out['withdraw']['default_amount'] = $this->numberOut($this->clampAmount(5000.0, (float) $wdSel['min'], (float) $wdSel['max']));
        } else {
            $out['withdraw']['quick_amounts'] = [];
            $out['withdraw']['default_amount'] = null;
        }

        // only a verified account can be paid, so only those are offered on the hub
        $accounts = [];
        foreach ($this->bankAccountsSource() as $a) {
            if ($a['status'] === 'verified') {
                $accounts[] = ['id' => $a['id'], 'label' => $a['title'] . ' - ' . $a['number'], 'selected' => false];
            }
        }
        $out['withdraw']['bank_accounts'] = $accounts;

        // the "Important Information" lines: real numbers
        $depSpan = $this->limitSpan($dep);
        $wdSpan = $this->limitSpan($wd);
        $hours = max(1, (int) config('payment.withdrawal.processing_hours', 24));
        $feeDeposit = $this->percent('finance.deposit.fee_percentage');
        $feeWithdraw = $this->percent('finance.withdrawal.fee_percentage');
        $out['info']['items'] = [
            ['label' => 'Minimum Deposit', 'value' => $depSpan !== null ? $this->moneyText($depSpan[0]) : 'Not available'],
            ['label' => 'Minimum Withdrawal', 'value' => $wdSpan !== null ? $this->moneyText($wdSpan[0]) : 'Not available'],
            ['label' => 'Processing Time', 'value' => 'Up to ' . $hours . ' Hours'],
            $feeDeposit > 0 || $feeWithdraw > 0
                ? ['label' => 'Fees', 'value' => 'Deposit ' . $this->pctText($feeDeposit) . ', Withdrawal ' . $this->pctText($feeWithdraw)]
                : ['label' => 'No Fees', 'value' => ''],
        ];

        return $out;
    }

    /** One deposit method page: limits, quick amounts and the default amount of the real rail. */
    public function depositMethod(string $key): ?array
    {
        $page = parent::depositMethod($key);
        if ($page === null) {
            return null;
        }
        $min = (float) $page['method']['min'];
        $max = (float) $page['method']['max'];
        $page['chips'] = $this->chipsWithin([100, 300, 500, 1000, 3000, 5000], $min, $max);
        $page['amount'] = $this->numberOut($this->clampAmount(1000.0, $min, $max));
        $page['coins'] = [];
        $page['banks'] = [];
        if ($key === 'qr-payment') {
            $page['qr'] = null; // the sample's picture is not a scannable code; the real QR is created per deposit
        }

        // the texts that sit next to the form on a method page: written for what the real rail does
        $rail = (string) ($page['method']['rail'] ?? '');
        if ($rail === self::RAIL_BANK) {
            $page['banks'] = $this->banksSource();
            $page['note'] = 'You can send from any Thai bank. Please send from an account in your own name - a transfer that cannot be matched to you is held for a manual check.';
        }
        if ($rail === self::RAIL_PROMPTPAY) {
            $minutes = $this->qrExpiryMinutes();
            $page['ways'] = [
                ['img' => 'm-qr.png', 'svg' => null, 't' => 'Scan the QR code', 'd' => 'Open your banking app, choose Scan and point it at the PromptPay QR on the payment page. The amount is filled in for you.'],
                ['img' => null, 'svg' => 'i-wallet', 't' => 'Pay the exact amount', 'd' => 'The QR code is made for this deposit only. Do not change the amount in your banking app - a different amount cannot be matched.'],
            ];
            $page['facts'] = [
                ['i-clock', 'Valid for ' . $minutes . ' minutes', 'Every QR code is made for one payment and expires after ' . $minutes . ' minutes.'],
                ['i-lock', 'One payment per code', 'Never reuse a QR code or share it - always use the one on your payment page.'],
                ['i-bolt', 'Credited automatically', 'Your balance updates as soon as the payment is matched.'],
            ];
        }
        if ($rail === self::RAIL_TRUEMONEY) {
            $page['ready'] = [
                'You have a TrueMoney Wallet with enough balance for the voucher.',
                'You can create a Gift Voucher in the app and copy its link.',
                'The voucher is worth between ' . $this->moneyText($min) . ' and ' . $this->moneyText($max) . '.',
                'You keep the voucher link private until you paste it here.',
            ];
            $page['note'] = 'Paste the voucher link only on the payment page of this site. Each link works once - never send it to anyone, even if they say they are from support.';
        }

        return $page;
    }

    /** Deposit Amount Selection: quick amounts cover every open method (the page disables the ones outside the chosen method). */
    public function depositAmount(?string $method, ?float $amount): array
    {
        $out = parent::depositAmount($method, $amount);
        $span = $this->limitSpan($out['methods']);
        if ($span === null) {
            $out['chips'] = [];
            $out['defaults'] = ['amount' => null];
            $out['amount'] = null;
            $out['good_to_know'] = [];

            return $out;
        }
        $selected = $this->find($out['methods'], (string) $out['selected']) ?? $out['methods'][0];
        $default = $this->numberOut($this->clampAmount(1000.0, (float) $selected['min'], (float) $selected['max']));
        $out['chips'] = $this->chipsWithin([100, 300, 500, 1000, 3000, 5000, 10000, 20000], $span[0], $span[1]);
        $out['defaults'] = ['amount' => $default];
        if ($amount === null || $amount <= 0) {
            $out['amount'] = $default;
        }

        // "Good to know": only what is true for the rails that are really open
        $rails = array_map(static fn (array $m): string => (string) ($m['rail'] ?? ''), $out['methods']);
        $bank = in_array(self::RAIL_BANK, $rails, true);
        $promptPay = in_array(self::RAIL_PROMPTPAY, $rails, true);
        $voucher = in_array(self::RAIL_TRUEMONEY, $rails, true);
        $lines = [];
        if ($bank || $promptPay) {
            $lines[] = 'For a bank transfer or PromptPay, the exact amount you choose is the amount you pay on the next page.';
        }
        if ($voucher) {
            $lines[] = 'For TrueMoney, the value of the gift voucher you submit is the amount that is credited.';
        }
        if ($promptPay) {
            $lines[] = 'A PromptPay QR code is valid for ' . $this->qrExpiryMinutes() . ' minutes.';
        }
        if ($bank) {
            $lines[] = 'After a bank transfer, upload your slip within ' . $this->slipMaxAgeMinutes() . ' minutes.';
        }
        if ($bank || $promptPay) {
            $lines[] = 'Pay only from a bank account in your own name.';
        }
        $out['good_to_know'] = $lines;

        return $out;
    }

    /** Withdrawal Methods: the rules are the real ones of the backend (hold, review, verified own account, fee) */
    public function withdrawMethods(?string $selected): array
    {
        $out = parent::withdrawMethods($selected);
        $hours = max(1, (int) config('payment.withdrawal.processing_hours', 24));
        $pct = $this->percent('finance.withdrawal.fee_percentage');

        $rules = [
            'Your account name must match the name on the withdrawal account.',
            'Withdrawals are paid only to a verified bank account in your own name.',
            'Withdrawals are reviewed first, then paid - usually within ' . $hours . ' hours.',
            'The amount is held from your balance as soon as you send the request.',
        ];
        if ($pct > 0) {
            $rules[] = 'A fee of ' . $this->pctText($pct) . ' is deducted from the amount; the rest is sent to your account.';
        }
        $out['rules'] = $rules;

        return $out;
    }

    /**
     * Withdrawal Request: quick amounts that fit the method limits (the page disables the ones above your balance),
     * and only a VERIFIED account can be the payee - an account that is still under review is never preselected.
     */
    public function withdrawRequest(?string $method, ?string $account, ?float $amount): ?array
    {
        $out = parent::withdrawRequest($method, $account, $amount);
        if ($out === null) {
            return null;
        }
        $out['chips'] = $this->chipsWithin([500, 1000, 5000, 10000], (float) $out['method']['min'], (float) $out['method']['max']);

        // the "Before you submit" box: the real rules of the backend (no daily limit, no "one at a time" claim)
        $hours = max(1, (int) config('payment.withdrawal.processing_hours', 24));
        $pct = $this->percent('finance.withdrawal.fee_percentage');
        $before = [
            'Your request is reviewed first, then sent to your verified account - usually within ' . $hours . ' hours.',
            'The amount is held from your balance as soon as you submit.',
        ];
        if ($pct > 0) {
            $before[] = 'A fee of ' . $this->pctText($pct) . ' is deducted from the amount; the rest is sent to your account.';
        }
        $before[] = 'Large withdrawals may need identity verification first.';
        $out['before'] = $before;

        $verified = array_values(array_filter($out['accounts'], static fn (array $a): bool => ($a['status'] ?? '') === 'verified'));
        $out['accounts'] = $verified;
        if ($out['account'] !== null && ($out['account']['status'] ?? '') !== 'verified') {
            $out['account'] = null;
            foreach ($verified as $a) {
                if (! empty($a['default'])) {
                    $out['account'] = $a;
                }
            }
        }

        return $out;
    }

    /** "how to pay" lines: the sample's wording, corrected for the rails the backend really has */
    protected function payHow(string $method): array
    {
        return match ($method) {
            'promptpay' => [
                'Open your banking app and choose PromptPay or Scan.',
                'Scan the QR code shown on this page.',
                'Check the name and the amount, then confirm the payment.',
                'Your balance is updated automatically. Upload your slip only if it is not.',
            ],
            'truemoney' => [
                'Open TrueMoney Wallet and choose Gift Voucher.',
                'Create a voucher for the amount you want to deposit and copy its link.',
                'Paste the link on the right and press Submit.',
                'The voucher is redeemed and its value is added to your balance.',
            ],
            default => parent::payHow($method),
        };
    }

    /* ====================================================================================================
     * 3. WRITES  -  the real backend
     * ==================================================================================================== */

    /** why depositPayment() returned null although the request looked fine (plain text for the player) */
    public function paymentError(): ?string
    {
        return $this->paymentError;
    }

    /** state of the player's own deposit by reference (null = unknown or somebody else's) */
    public function openDepositState(string $reference): ?array
    {
        $deposit = $this->findDeposit($reference);
        if ($deposit === null) {
            return null;
        }

        // (Changed.) A bank deposit that staff approved but nothing has credited yet is still open for its slip.
        $status = $this->awaitsSlipProof($deposit) ? 'pending' : $this->depositUiStatus($deposit->status);

        return ['id' => (string) $deposit->reference_number, 'status' => $status];
    }

    /**
     * (Added.) True for a bank-transfer deposit that staff approved on the Deposits screen (the generic "Approve" button,
     * which by its own description credits nothing) before the player's slip arrived, and that nothing has credited.
     *
     * Such a deposit is NOT finished: the money is in the bank, the wallet has not changed, and the only thing allowed
     * to credit it is a provider-verified slip.  Treating it as "already being processed" made the page unreachable and
     * silently dropped the slip the player uploaded, so nobody could ever credit it.  It stays open for a slip; the slip
     * is verified and recorded for STAFF REVIEW (never auto-credited), and staff credit it with "Approve & credit".
     */
    protected function awaitsSlipProof(Deposit $deposit): bool
    {
        return $this->depositRail($deposit) === self::RAIL_BANK
            && $deposit->status === DepositStatus::Approved
            && $deposit->financial_transaction_id === null;
    }

    /**
     * "1000" / "1000.5" / "1000.50" -> exact two-decimal text ("1000.00").  Anything else (a symbol, an exponent,
     * three decimals, zero or less) -> null.  Money never goes through a rounded float.
     */
    protected function exactAmount(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $number = (float) $value;
            if (! is_finite($number) || abs($number * 100 - round($number * 100)) > 1e-6) {
                return null;
            }
            $text = number_format($number, 2, '.', '');
        } elseif (is_string($value)) {
            $text = trim($value);
            if (preg_match('/\A\d{1,12}(?:\.\d{1,2})?\z/D', $text) !== 1) {
                return null;
            }
            $text = number_format((float) $text, 2, '.', '');
        } else {
            return null;
        }

        return (float) $text > 0 ? $text : null;
    }

    protected function rangeMessage(array $limits): string
    {
        return 'Enter an amount between ' . $this->moneyText($limits[0]) . ' and ' . $this->moneyText($limits[1]) . '.';
    }

    /* ---------------------------------------------------------------------------------------------------
     * the payment page
     * --------------------------------------------------------------------------------------------------- */

    /**
     * Payment Details & Slip Verification.
     *   ?ref=DP-...            the player's own pending bank-transfer / PromptPay deposit (re-opened from the stored
     *                          provider answer; no provider is called)
     *   method=truemoney       the stateless voucher page (nothing exists until the voucher link is submitted)
     * Returns null when there is nothing honest to show; paymentError() then says why (or is null = just "not found").
     */
    public function depositPayment(?string $method, ?float $amount, ?string $reference = null): ?array
    {
        $this->paymentError = null;
        $methods = $this->depositMethodsSource();
        if ($methods === []) {
            $this->paymentError = 'Deposits are not available right now.';

            return null;
        }

        $reference = trim((string) $reference);
        if ($reference !== '') {
            return $this->storedPaymentPage($reference, $methods);
        }

        $m = $this->find($methods, (string) $method);
        if ($m !== null && ($m['rail'] ?? null) === self::RAIL_TRUEMONEY) {
            return $this->voucherPage($m, $methods, $amount);
        }

        // bank transfer / PromptPay need a real deposit first (POST player.funds.deposit.start)
        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $methods
     */
    protected function storedPaymentPage(string $reference, array $methods): ?array
    {
        $deposit = $this->findDeposit($reference);
        if ($deposit === null) {
            $this->paymentError = 'We could not find that deposit.';

            return null;
        }
        $rail = $this->depositRail($deposit);
        $m = $rail === null ? null : $this->railRow($methods, $this->depositUiKey($deposit), $rail);
        if ($rail === null || $rail === self::RAIL_TRUEMONEY || $m === null) {
            $this->paymentError = 'This deposit can no longer be paid from this page.';

            return null;
        }
        if ($this->depositUiStatus($deposit->status) !== 'pending' && ! $this->awaitsSlipProof($deposit)) {
            $this->paymentError = 'This deposit is no longer waiting for a payment.';

            return null;
        }

        // The stored provider answer is re-read, never re-requested: recover() cannot call a provider.
        try {
            $recovered = app(DepositCheckoutService::class)->recover($deposit);
        } catch (Throwable $e) {
            if (! $e instanceof FinancialException) {
                report($e);
            }
            $this->paymentError = 'This payment page could not be reopened. Please start a new deposit.';

            return null;
        }
        $gateway = $recovered['gateway_response'] ?? null;
        if (! $gateway instanceof GatewayDepositResponse || ! $gateway->successful) {
            $this->paymentError = 'The payment details are not available for this deposit. Please start a new deposit or contact Support.';

            return null;
        }
        $meta = $gateway->metadata;

        $rows = [];
        $copy = '';
        $qr = null;
        $note = '';
        $expires = null;
        $expired = false;
        $seconds = 0;

        if ($rail === self::RAIL_BANK) {
            $bank = $this->bankInstructions($meta);
            if ($bank === null) {
                $this->paymentError = 'The bank details are not available for this deposit. Please contact Support.';

                return null;
            }
            $rows = [
                ['label' => 'Bank', 'value' => $bank['bank']],
                ['label' => 'Account Number', 'value' => $bank['number']],
                ['label' => 'Account Name', 'value' => $bank['name']],
            ];
            if ($bank['note'] !== '') {
                $rows[] = ['label' => 'Note', 'value' => $bank['note']];
            }
            $copy = preg_replace('/\D+/', '', $bank['number']) ?? '';
            // A bank transfer has no hard expiry, so no countdown is shown: the slip just has to be recent
            // (slip_verification.max_age_minutes) and the page says so in words.
            $note = 'Transfer exactly ' . $this->moneyText((float) $deposit->amount) . ' from an account in your own name, then upload your slip within '
                . $this->slipMaxAgeMinutes() . ' minutes of the transfer.';
        } else { // PromptPay: a one-time QR with a real expiry
            $payload = $meta['qr_payload'] ?? null;
            $expires = $this->promptPayExpiry($deposit, $meta);
            if (! is_string($payload) || trim($payload) === '' || $expires === null) {
                $this->paymentError = 'The PromptPay QR code is not available for this deposit. Please start a new deposit.';

                return null;
            }
            $seconds = max(0, $expires->getTimestamp() - time());
            $expired = $seconds <= 0;
            if (! $expired) {
                try {
                    $qr = ['image' => null, 'sample' => false, 'svg' => QrSvg::svg($payload, 'M', 4, 'PromptPay payment QR code')];
                } catch (Throwable $e) {
                    report($e);
                    $this->paymentError = 'The PromptPay QR code could not be drawn. Please start a new deposit.';

                    return null;
                }
            }
            $payee = trim((string) ($meta['merchant_name'] ?? ''));
            if ($payee !== '') {
                $rows[] = ['label' => 'Pay to', 'value' => $payee];
            }
            $note = $expired
                ? 'This QR code has expired - never pay an expired code. If you have already paid, your balance is updated as soon as the payment is matched; otherwise start a new deposit.'
                : 'Pay exactly ' . $this->moneyText((float) $deposit->amount) . ' - a different amount cannot be matched. This QR code is valid until the timer runs out and your balance is updated automatically.';
        }

        return [
            'method' => $m + ['fee_label' => $this->feeLabel($m)],
            'tabs' => $this->tabs($methods, (string) $m['key'], 'deposit'),
            'amount' => round((float) $deposit->amount, 2),
            'fee' => round((float) $deposit->fee, 2),
            'credit' => round((float) $deposit->net_amount, 2),
            'reference' => (string) $deposit->reference_number,
            'expires_at' => $this->iso($expires),
            'expires_seconds' => $seconds,
            'expired' => $expired,
            'rows' => $rows,
            'copy' => $copy,
            'qr' => $qr,
            'crypto' => null,
            'proof' => $m['proof'],
            'slip' => $this->slipBox(),
            'note' => $note,
            'checks' => [
                'The slip shows the amount you transferred',
                'The date and time of the transfer are visible',
                'The sender and receiver names are readable',
                'The image is not cropped, edited or blurry',
            ],
            'how' => $this->payHow((string) $m['key']),
        ];
    }

    /**
     * The TrueMoney voucher page.  Nothing is created here: the voucher link the player pastes decides the amount
     * that is credited, so no amount, fee or countdown is promised by this page.
     *
     * @param  array<string, mixed>  $m
     * @param  array<int, array<string, mixed>>  $methods
     */
    protected function voucherPage(array $m, array $methods, ?float $amount): array
    {
        $amount = $amount !== null && $amount > 0 ? round($amount, 2) : (float) $m['min'];
        $fee = self::fee($amount, (float) $m['fee_pct'], (float) $m['fee_flat']);

        return [
            'method' => $m + ['fee_label' => $this->feeLabel($m)],
            'tabs' => $this->tabs($methods, (string) $m['key'], 'deposit'),
            'amount' => $amount,
            'fee' => $fee,
            'credit' => round($amount - $fee, 2),
            'reference' => '',
            'expires_at' => null,
            'expires_seconds' => 0,
            'expired' => false,
            'rows' => [],
            'copy' => '',
            'qr' => null,
            'crypto' => null,
            'proof' => 'voucher',
            'slip' => $this->slipBox(),
            'note' => 'Each voucher link works once. Never share it - anyone who has the link can redeem it.',
            'checks' => [],
            'how' => $this->payHow('truemoney'),
        ];
    }

    /** what the upload box of the payment page needs to know about a slip */
    protected function slipBox(): array
    {
        return [
            'max_mb' => static::slipMaxMb(),
            'accept' => static::slipAccept(),
            'types' => static::slipTypesText(),
            'extra_fields' => static::slipExtraFields(),
        ];
    }

    /**
     * The method row that serves a deposit: the row with the deposit's own key, otherwise any open method on the
     * same rail (PromptPay and "QR Payment" are one rail under two names).
     *
     * @param  array<int, array<string, mixed>>  $methods
     * @return array<string, mixed>|null
     */
    protected function railRow(array $methods, string $key, string $rail): ?array
    {
        $exact = $this->find($methods, $key);
        if ($exact !== null && ($exact['rail'] ?? null) === $rail) {
            return $exact;
        }
        foreach ($methods as $row) {
            if (($row['rail'] ?? null) === $rail) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The bank-transfer instructions out of the gateway answer (BankTransferGateway: bank_name, account_number,
     * account_name, instructions).  null = incomplete -> the page is not shown (a half-filled or invented account is
     * worse than none).
     *
     * @param  array<string, mixed>  $meta
     * @return array{bank:string,number:string,name:string,note:string}|null
     */
    protected function bankInstructions(array $meta): ?array
    {
        $in = $meta['instructions'] ?? null;
        if (! is_array($in)) {
            return null;
        }
        $bank = is_string($in['bank_name'] ?? null) ? trim($in['bank_name']) : '';
        $number = is_string($in['account_number'] ?? null) ? trim($in['account_number']) : '';
        $name = is_string($in['account_name'] ?? null) ? trim($in['account_name']) : '';
        if ($bank === '' || $number === '' || $name === '') {
            return null;
        }

        return [
            'bank' => $bank,
            'number' => $number,
            'name' => $name,
            'note' => is_string($in['instructions'] ?? null) ? trim($in['instructions']) : '',
        ];
    }

    /** the moment a PromptPay QR stops being valid: the gateway answer first, the value stored on the deposit second */
    protected function promptPayExpiry(Deposit $deposit, ?array $gatewayMeta = null): ?DateTimeImmutable
    {
        $stored = is_array($deposit->metadata) ? $deposit->metadata : [];
        $raw = $gatewayMeta['expires_at'] ?? ($stored['promptpay_expires_at'] ?? null);
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($raw);
        } catch (Throwable) {
            return null;
        }
    }

    protected function promptPayStillOpen(Deposit $deposit, int $marginSeconds): bool
    {
        $expires = $this->promptPayExpiry($deposit);

        return $expires !== null && $expires->getTimestamp() - time() > $marginSeconds;
    }

    /** can the player really pay from what the provider answered?  (QR + expiry for PromptPay, a full account for a bank transfer) */
    protected function gatewayAnswerUsable(string $rail, mixed $gateway): bool
    {
        if (! $gateway instanceof GatewayDepositResponse || ! $gateway->successful) {
            return false;
        }
        $meta = $gateway->metadata;

        return match ($rail) {
            self::RAIL_PROMPTPAY => is_string($meta['qr_payload'] ?? null) && trim($meta['qr_payload']) !== ''
                && is_string($meta['expires_at'] ?? null) && trim($meta['expires_at']) !== '',
            self::RAIL_BANK => $this->bankInstructions($meta) !== null,
            default => false,
        };
    }

    /* ---------------------------------------------------------------------------------------------------
     * starting a deposit
     * --------------------------------------------------------------------------------------------------- */

    /**
     * An open pending deposit of the same player, rail and amount that is still worth paying (so a player who opens
     * the page twice does not leave a pile of pending rows).  PromptPay: only while its QR still has time left.
     */
    protected function reusablePendingDeposit(User $user, string $rail, PaymentMethod $paymentMethod, string $amountText): ?Deposit
    {
        if (! (bool) $this->cfg('reuse_pending', true)) {
            return null;
        }
        $window = $rail === self::RAIL_PROMPTPAY ? max(1, $this->qrExpiryMinutes() - 2) : $this->slipMaxAgeMinutes();
        $candidates = Deposit::query()
            ->where('user_id', $user->getKey())
            ->where('method', $paymentMethod->value)
            ->where('status', DepositStatus::Pending->value)
            ->where('amount', $amountText)
            ->where('created_at', '>=', now()->subMinutes($window))
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        foreach ($candidates as $deposit) {
            if ($this->depositRail($deposit) !== $rail) {
                continue; // e.g. a TrueMoney voucher deposit is booked as a bank-transfer one
            }
            if ($rail === self::RAIL_PROMPTPAY && ! $this->promptPayStillOpen($deposit, 60)) {
                continue;
            }

            return $deposit;
        }

        return null;
    }

    /**
     * Creates (or re-opens) the deposit behind a payment page: POST player.funds.deposit.start.
     *
     * The idempotency key is derived from the player, the method, the exact amount and the per-render nonce of the
     * form, so a double click or a refresh of the POST can never create a second deposit or call the provider twice.
     *
     * @return array{ok:bool,reference:?string,message:string}
     */
    public function startDeposit(string $method, float $amount, ?string $nonce = null): array
    {
        $this->paymentError = null;
        $this->forgetMemo();
        $user = $this->authUser();
        $row = $this->find($this->depositMethodsSource(), $method);
        if ($user === null || $row === null) {
            return ['ok' => false, 'reference' => null, 'message' => 'This deposit method is not available right now. Please choose another one.'];
        }

        $rail = (string) $row['rail'];
        $paymentMethod = $this->paymentMethodForRail($rail);
        if ($paymentMethod === null) {
            return ['ok' => true, 'reference' => null, 'message' => '']; // TrueMoney: nothing exists before the voucher is submitted
        }

        $text = $this->exactAmount($amount);
        $limits = $this->depositLimits($rail);
        if ($text === null) {
            return ['ok' => false, 'reference' => null, 'message' => 'Enter a valid amount with at most two decimals.'];
        }
        if ($limits === null || (float) $text < $limits[0] || (float) $text > $limits[1]) {
            return ['ok' => false, 'reference' => null, 'message' => $limits === null ? 'This deposit method is not available right now.' : $this->rangeMessage($limits)];
        }
        $wallet = $this->wallet();
        if ($wallet === null) {
            return ['ok' => false, 'reference' => null, 'message' => 'No THB wallet is available for this account. Please contact Support.'];
        }

        $existing = $this->reusablePendingDeposit($user, $rail, $paymentMethod, $text);
        if ($existing !== null) {
            return ['ok' => true, 'reference' => (string) $existing->reference_number, 'message' => ''];
        }

        $seed = is_string($nonce) && $nonce !== '' ? $nonce : bin2hex(random_bytes(16));
        $key = 'fc-' . hash('sha256', $user->getKey() . '|' . $row['key'] . '|' . $text . '|' . $seed);

        try {
            $result = app(PaymentInitiationService::class)->initiateDeposit(
                wallet: $wallet,
                amount: Money::of($text, $this->currency()),
                method: $paymentMethod,
                idempotencyKey: $key,
                options: [
                    'ip' => $this->clientIp(),
                    'user_agent' => $this->userAgent(),
                    'metadata' => ['source' => 'funds_center'],
                ],
            );
        } catch (\App\Exceptions\SelfExclusionException) {
            return ['ok' => false, 'reference' => null, 'message' => 'Deposits are not available on your account right now. Please contact Support if you need help.'];
        } catch (\App\Exceptions\ResponsibleGamingLimitException) {
            return ['ok' => false, 'reference' => null, 'message' => 'This deposit would go over one of your deposit limits. Please choose a smaller amount or wait until the limit period resets.'];
        } catch (FinancialException $e) {
            return ['ok' => false, 'reference' => null, 'message' => $this->depositStartMessage($e)];
        } catch (Throwable $e) {
            report($e);

            return ['ok' => false, 'reference' => null, 'message' => 'The deposit could not be started. Please try again in a moment.'];
        } finally {
            $this->forgetMemo();
        }

        $deposit = $result['deposit'] ?? null;
        if (! $deposit instanceof Deposit) {
            return ['ok' => false, 'reference' => null, 'message' => 'The deposit could not be started. Please try again in a moment.'];
        }
        // fail closed: the page is only opened when the provider's answer holds what the player needs to pay
        if (! $this->gatewayAnswerUsable($rail, $result['gateway_response'] ?? null)) {
            return ['ok' => false, 'reference' => null, 'message' => 'The payment details could not be prepared. Please try again, or contact Support if it keeps happening.'];
        }

        return ['ok' => true, 'reference' => (string) $deposit->reference_number, 'message' => ''];
    }

    protected function depositStartMessage(FinancialException $e): string
    {
        return match ($e->errorCode()) {
            'real_money_disabled' => 'Deposits are temporarily unavailable. Please try again later.',
            'payment_method_not_allowed', 'payment_gateway_disabled', 'payment_gateway_unavailable', 'unsupported_gateway_currency'
                => 'This deposit method is not available right now. Please choose another one.',
            'deposit_player_unavailable' => 'Deposits are not available for this account right now. Please contact Support.',
            'deposit_amount_out_of_range' => 'That amount is outside the allowed range. Please check the minimum and maximum and try again.',
            'checkout_outcome_unknown', 'checkout_response_unproven', 'payment_initiation_replay_unproven', 'checkout_request_conflict'
                => 'We could not confirm this payment request. Please check Transaction History before you try again - a new deposit may already be waiting there.',
            default => 'The deposit could not be started. Please check the amount and try again.',
        };
    }

    /* ---------------------------------------------------------------------------------------------------
     * confirming a deposit: slip upload or TrueMoney voucher link
     * --------------------------------------------------------------------------------------------------- */

    /**
     * The player confirms a deposit.  $input: method, reference, voucher (TrueMoney only).  The amount is never taken
     * from the form: a slip is checked against the amount stored on the deposit, a voucher by its own value.
     *
     * @return array{ok:bool,id:?string,message:string}
     */
    public function createDeposit(array $input, ?UploadedFile $slip): array
    {
        $method = (string) ($input['method'] ?? '');
        $row = $this->find($this->depositMethodsSource(), $method);
        if ($row === null) {
            return $this->failure('This deposit method is not available right now.');
        }

        return ($row['rail'] ?? null) === self::RAIL_TRUEMONEY
            ? $this->redeemTrueMoneyVoucher($input)
            : $this->submitSlip($row, $input, $slip);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{ok:bool,id:?string,message:string}
     */
    protected function submitSlip(array $row, array $input, ?UploadedFile $slip): array
    {
        $user = $this->authUser();
        $deposit = $this->findDeposit((string) ($input['reference'] ?? ''));
        if ($user === null || $deposit === null) {
            return $this->failure('We could not find this deposit. Please start a new deposit.');
        }
        $reference = (string) $deposit->reference_number;
        if ($this->depositRail($deposit) !== ($row['rail'] ?? null)) {
            return $this->failure('This deposit belongs to a different payment method.');
        }
        if ($this->depositUiStatus($deposit->status) !== 'pending' && ! $this->awaitsSlipProof($deposit)) {
            return ['ok' => true, 'id' => $reference, 'message' => 'This deposit is already being processed. You can follow its status below.'];
        }

        if ($slip === null) {
            if (($row['proof'] ?? '') === 'optional') {
                return ['ok' => true, 'id' => $reference, 'message' => 'Your payment is matched automatically and your balance is updated as soon as the bank confirms it. You can follow its status below.'];
            }

            return $this->failure('Please attach a photo or screenshot of your transfer slip.');
        }

        try {
            $verification = app(BankSlipVerificationService::class)->verify(
                user: $user,
                image: $slip,
                qrPayload: null,
                claimedAmount: number_format((float) $deposit->amount, 2, '.', ''),
                clientIp: $this->clientIp(),
                deposit: $deposit,
            );
        } catch (FinancialException $e) {
            if ($e->errorCode() === 'slip_credit_unconfirmed') {
                $this->forgetMemo();

                return ['ok' => true, 'id' => $reference, 'message' => 'Your slip was verified but your balance has not been updated yet. Our team will check it - you can follow its status below.'];
            }

            return $this->failure($this->slipErrorMessage($e));
        } catch (Throwable $e) {
            report($e);

            return $this->failure('The slip could not be processed. Please try again, or contact Support if it keeps happening.');
        } finally {
            $this->forgetMemo();
        }

        return $this->slipOutcome($verification, $deposit);
    }

    /**
     * What the player is told after a slip was recorded.  Only the backend's own verdict decides the wording:
     * "credited" is never said unless the verification really is Credited.
     *
     * @return array{ok:bool,id:?string,message:string}
     */
    protected function slipOutcome(DepositSlipVerification $verification, Deposit $deposit): array
    {
        $status = $verification->status;
        $reason = is_string($verification->review_reason) ? $verification->review_reason : null;
        $reference = (string) $deposit->reference_number;

        return match (true) {
            $status === SlipVerificationStatus::Credited => ['ok' => true, 'id' => $reference, 'message' => 'Your slip was verified and your deposit was credited to your balance.'],
            $status === SlipVerificationStatus::Verified => ['ok' => true, 'id' => $reference, 'message' => 'Your slip was verified. Your balance will be updated in a moment - you can follow its status below.'],
            $status === SlipVerificationStatus::Pending => ['ok' => true, 'id' => $reference, 'message' => 'Your slip was received and is being checked. You can follow its status below.'],
            $status === SlipVerificationStatus::NeedsReview => ['ok' => true, 'id' => $reference, 'message' => 'Your slip was received and needs a manual check by our team. You can follow its status below.'],
            $status === SlipVerificationStatus::Duplicate => $this->failure($this->slipRejectionMessage($reason ?? 'duplicate', $deposit)),
            $status === SlipVerificationStatus::Expired => $this->failure($this->slipRejectionMessage($reason ?? 'expired', $deposit)),
            default => $this->failure($this->slipRejectionMessage($reason, $deposit)),
        };
    }

    protected function slipRejectionMessage(?string $reason, Deposit $deposit): string
    {
        return match ($reason) {
            'amount_mismatch', 'provider_amount_invalid' => 'The amount on the slip does not match your deposit of ' . $this->moneyText((float) $deposit->amount) . '. Transfer the exact amount shown on the payment page.',
            'receiver_mismatch' => 'The slip does not show a transfer to the account on the payment page. Please check the account and try again.',
            'currency_mismatch' => 'The slip is not in Thai baht, so it cannot be used for this deposit.',
            'duplicate', 'provider_duplicate', 'trans_ref_already_seen' => 'This slip has already been used.',
            'expired', 'slip_expired' => 'This slip is too old. Slips must be uploaded within ' . $this->slipMaxAgeMinutes() . ' minutes of the transfer. Please contact Support if you already paid.',
            'future_dated' => 'The date on this slip is in the future. Please upload the original slip.',
            'upload_scan_not_clean' => 'The file did not pass our safety check. Please upload the original slip image.',
            default => 'We could not verify this slip. Check that it is clear, complete and for the right amount, then try again or contact Support.',
        };
    }

    protected function slipErrorMessage(FinancialException $e): string
    {
        return match ($e->errorCode()) {
            'slip_verification_not_configured', 'slip_provider_not_configured' => 'Slip checking is not available right now. Please contact Support with your slip.',
            'slip_invalid', 'slip_upload_rejected' => 'The slip image could not be checked safely. Please upload a clear JPG or PNG of the original slip.',
            'slip_image_too_large' => 'The slip image is too large. The maximum size is ' . number_format(static::slipMaxMb(), 1) . ' MB.',
            'real_money_disabled' => 'Deposits are temporarily unavailable. Please try again later.',
            default => 'The slip could not be processed. Please try again, or contact Support if it keeps happening.',
        };
    }

    /**
     * @return array{ok:bool,id:?string,message:string}
     */
    protected function redeemTrueMoneyVoucher(array $input): array
    {
        $user = $this->authUser();
        if ($user === null) {
            return $this->failure('Please sign in again.');
        }
        $voucher = trim((string) ($input['voucher'] ?? ''));
        if ($voucher === '') {
            return $this->failure('Paste your TrueMoney gift voucher link.');
        }
        if (mb_strlen($voucher) > 300) {
            return $this->failure($this->trueMoneyMessage('truemoney_voucher_invalid'));
        }

        try {
            $result = app(TrueMoneyWalletService::class)->redeemVoucher($user, $voucher, $this->clientIp());
        } catch (FinancialException $e) {
            return $this->failure($this->trueMoneyMessage($e->errorCode()));
        } catch (Throwable $e) {
            report($e);

            return $this->failure($this->trueMoneyMessage(null));
        } finally {
            $this->forgetMemo();
        }

        if (($result['success'] ?? false) !== true) {
            return $this->failure($this->trueMoneyMessage(null));
        }
        $amount = isset($result['amount']) && is_numeric($result['amount']) ? (float) $result['amount'] : null;
        $reference = is_string($result['deposit_reference'] ?? null) && $result['deposit_reference'] !== '' ? $result['deposit_reference'] : null;
        $fee = $this->percent('finance.deposit.fee_percentage') > 0;
        $text = $amount !== null ? 'Your ' . $this->moneyText($amount) . ' voucher was redeemed' : 'Your voucher was redeemed';

        return [
            'ok' => true,
            'id' => $reference,
            'message' => $text . ($fee ? '. It is credited to your balance after the fee shown in Transaction History.' : ' and added to your balance.'),
        ];
    }

    protected function trueMoneyMessage(?string $code): string
    {
        return match ($code) {
            'truemoney_voucher_invalid' => 'That is not a valid TrueMoney gift voucher link. Copy the full link - it starts with https://gift.truemoney.com/campaign/?v=',
            'truemoney_voucher_already_processed' => 'This voucher has already been used.',
            'truemoney_voucher_rejected' => 'TrueMoney did not accept this voucher. It may already be used, expired, or not a gift voucher. Nothing was added to your balance.',
            'truemoney_fraud_denied', 'truemoney_risk_check_unavailable' => 'This voucher cannot be accepted right now. Please contact Support.',
            'truemoney_daily_count_limit' => 'You have reached the daily limit of voucher deposits. Please try again tomorrow.',
            'truemoney_daily_amount_limit' => 'This voucher would go over your daily voucher deposit limit. Try a smaller voucher or come back tomorrow.',
            'truemoney_not_configured', 'truemoney_api_not_acknowledged' => 'TrueMoney deposits are not available right now.',
            'real_money_disabled' => 'Deposits are temporarily unavailable. Please try again later.',
            'truemoney_processing_unavailable', 'truemoney_user_invalid' => 'We could not process the voucher right now. It was not redeemed - please try again in a few minutes.',
            'truemoney_outcome_unknown', 'truemoney_voucher_outcome_unknown', 'truemoney_review_required', 'truemoney_credit_proof_missing',
            'truemoney_state_conflict', 'truemoney_deposit_not_creditable', 'truemoney_credit_unconfirmed'
                => 'We could not confirm the result of this voucher yet. Please do not use the voucher link again. Check Transaction History in a few minutes and contact Support if your balance has not changed.',
            default => 'The voucher could not be processed. If your balance does not change, check Transaction History or contact Support, and do not use the link again.',
        };
    }

    /* ---------------------------------------------------------------------------------------------------
     * withdrawal
     * --------------------------------------------------------------------------------------------------- */

    /**
     * The player requests a withdrawal.  $input: method, account (the id of one of the player's bank accounts),
     * amount, nonce.  Same two steps as Api\V1\WithdrawalController::store: the request with the hold, then the KYC
     * gate (which can only detain it, never lose it).
     *
     * @return array{ok:bool,id:?string,message:string}
     */
    public function createWithdrawal(array $input): array
    {
        $this->forgetMemo();
        $user = $this->authUser();
        if ($user === null) {
            return $this->failure('Please sign in again.');
        }
        $row = $this->find($this->withdrawMethodsSource(), (string) ($input['method'] ?? ''));
        if ($row === null) {
            return $this->failure('This withdrawal method is not available right now.');
        }

        $text = $this->exactAmount($input['amount'] ?? null);
        if ($text === null) {
            return $this->failure('Enter a valid amount with at most two decimals.');
        }
        $limits = $this->withdrawLimits();
        if ($limits === null) {
            return $this->failure('Withdrawals are not available right now. Please try again later.');
        }
        if ((float) $text < $limits[0] || (float) $text > $limits[1]) {
            return $this->failure($this->rangeMessage($limits));
        }

        $accountId = (int) preg_replace('/\D+/', '', (string) ($input['account'] ?? ''));
        $chosen = null;
        if ($accountId > 0) {
            foreach ($this->memberBankAccounts($user) as $account) {
                if ((int) $account->getKey() === $accountId) {
                    $chosen = $account;
                    break;
                }
            }
        }
        if ($chosen === null) {
            return $this->failure('Choose the bank account that should receive the money.');
        }
        if ($chosen->status !== BankAccountStatus::Verified) {
            return $this->failure('Only a verified bank account can receive a withdrawal. Choose a verified account, or wait until this one has been verified.');
        }

        $nonce = trim((string) ($input['nonce'] ?? ''));
        if (preg_match('/\A[A-Za-z0-9-]{8,64}\z/D', $nonce) !== 1) {
            return $this->failure('This page has expired. Please reload it and try again.');
        }
        $wallet = $this->wallet();
        if ($wallet === null) {
            return $this->failure('No THB wallet is available for this account. Please contact Support.');
        }
        $key = 'fc-w-' . hash('sha256', $user->getKey() . '|' . $accountId . '|' . $text . '|' . $nonce);

        try {
            $withdrawal = app(WithdrawalRequestWithHoldService::class)->request(
                wallet: $wallet,
                amount: Money::of($text, $this->currency()),
                method: PaymentMethod::BankTransfer,
                idempotencyKey: $key,
                options: [
                    // the payout details (bank code, account name, last 4) are read from the verified account by the service
                    'member_bank_account_id' => $accountId,
                    'ip' => $this->clientIp(),
                ],
            );
        } catch (InsufficientBalanceException) {
            $available = $this->balance()['available'];

            return $this->failure('Your available balance is ' . $this->moneyText($available) . ', which is not enough for this withdrawal.');
        } catch (WithdrawalException $e) {
            return $this->failure($this->withdrawalErrorMessage($e, $limits));
        } catch (FinancialException $e) {
            return $this->failure($this->withdrawalErrorMessage($e, $limits));
        } catch (Throwable $e) {
            report($e);

            return $this->failure('The withdrawal could not be requested. Nothing was taken from your balance. Please try again in a moment.');
        } finally {
            $this->forgetMemo();
        }

        // The money is held and the request is recorded.  The KYC gate decides whether it waits for identity
        // verification; whatever happens in it, the request itself stands.
        $detained = false;
        try {
            $gate = app(WithdrawalKycGateService::class);
            if ($gate->requiresGate($withdrawal)) {
                try {
                    $gate->gate($withdrawal);
                } catch (WithdrawalKycException) {
                    $detained = true;
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
        $withdrawal = $withdrawal->fresh() ?? $withdrawal;
        if ($withdrawal->status === WithdrawalStatus::KycRequired) {
            $detained = true;
        }

        return [
            'ok' => true,
            'id' => (string) $withdrawal->reference_number,
            'message' => $detained
                ? 'Your request was received and the amount is on hold. Identity verification is needed before it can be reviewed - please contact Support.'
                : 'Your withdrawal request was submitted. You can follow its status below.',
        ];
    }

    /**
     * @param  array{0:float,1:float}  $limits
     */
    protected function withdrawalErrorMessage(FinancialException $e, array $limits): string
    {
        return match ($e->errorCode()) {
            'real_money_disabled', 'withdrawals_disabled', 'withdrawal_method_unavailable' => 'Withdrawals are not available right now. Please try again later.',
            'bank_account_required', 'bank_account_not_found' => 'Choose the bank account that should receive the money.',
            'bank_account_not_verified' => 'Only a verified bank account can receive a withdrawal. Choose a verified account, or wait until this one has been verified.',
            'withdrawal_amount_out_of_range' => $this->rangeMessage($limits),
            'withdrawal_idempotency_conflict' => 'This request was already sent with different details. Please check Transaction History.',
            'withdrawal_refund_exposure_pending', 'withdrawal_refund_exposure_unproven' => 'Your withdrawal is on hold while a recent card payment is being settled. Please contact Support.',
            'withdrawal_wallet_not_debitable' => 'Your wallet cannot be used for withdrawals right now. Please contact Support.',
            'kyc_gate_withdrawal_denied' => 'A withdrawal of this size needs a verified identity. Please complete identity verification, then try again.',
            default => 'The withdrawal could not be requested. Nothing was taken from your balance. Please check the details and try again.',
        };
    }

    /* ---------------------------------------------------------------------------------------------------
     * bank accounts and support
     * --------------------------------------------------------------------------------------------------- */

    /**
     * The player adds a payout account.  $input: method, bank (a bank name offered in the form), account_number,
     * account_name, default?.  It can receive withdrawals only after it has been verified.
     *
     * @return array{ok:bool,id:?string,message:string}
     */
    public function saveBankAccount(array $input): array
    {
        $user = $this->authUser();
        if ($user === null) {
            return $this->failure('Please sign in again.');
        }
        if ((string) ($input['method'] ?? 'bank-transfer') !== 'bank-transfer') {
            return $this->failure('Only bank accounts can be added.');
        }

        $code = $this->bankCodeForName((string) ($input['bank'] ?? ''));
        if ($code === null) {
            return $this->failure('Choose one of the listed banks.');
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['account_name'] ?? '')));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 160) {
            return $this->failure('Enter the account name exactly as it appears on the account (2-160 characters).');
        }
        $number = trim((string) ($input['account_number'] ?? ''));
        $minDigits = max(1, (int) config('rewards.bank_accounts.account_number_min_digits', 6));
        $maxDigits = max($minDigits, (int) config('rewards.bank_accounts.account_number_max_digits', 24));
        $digits = preg_replace('/\D+/', '', $number) ?? '';
        if (preg_match('/\A[0-9\-\s]+\z/D', $number) !== 1 || strlen($digits) < $minDigits || strlen($digits) > $maxDigits) {
            return $this->failure('Enter the account number using digits only (' . $minDigits . '-' . $maxDigits . ' digits).');
        }

        try {
            $account = app(MemberBankAccountService::class)->add($user, $code, $name, $number, ! empty($input['default']));
        } catch (FinancialException $e) {
            return $this->failure(match ($e->errorCode()) {
                'invalid_bank_account_details' => 'Please check the bank, the account name and the account number.',
                'bank_account_duplicate', 'bank_account_limit_exceeded' => $e->getMessage(), // already written for the player
                default => 'The account could not be added. Please check the details and try again.',
            });
        } catch (Throwable $e) {
            report($e);

            return $this->failure('The account could not be added. Please try again in a moment.');
        } finally {
            $this->forgetMemo();
        }

        return ['ok' => true, 'id' => (string) $account->getKey(), 'message' => 'Your account was added. It can receive withdrawals once it has been verified.'];
    }

    /**
     * The player sends a message to support.  $input: topic, transaction?, message.  It becomes a real support
     * case; the case reference is shown so the player can quote it.
     *
     * @return array{ok:bool,id:?string,message:string}
     */
    public function sendSupportMessage(array $input, ?UploadedFile $file): array
    {
        $user = $this->authUser();
        if ($user === null) {
            return $this->failure('Please sign in again.');
        }
        $message = trim((string) ($input['message'] ?? ''));
        if (mb_strlen($message) < 3) {
            return $this->failure('Please write a few words about your question.');
        }
        $topic = trim((string) ($input['topic'] ?? ''));
        $category = match ($topic) {
            'Deposit', 'Slip verification' => 'payment',
            'Withdrawal' => 'withdrawal',
            'Bank account' => 'account',
            'Security' => 'security',
            default => 'other',
        };
        $transaction = trim((string) preg_replace('/[^A-Za-z0-9_.:-]+/', '', (string) ($input['transaction'] ?? '')));
        $transaction = mb_substr($transaction, 0, 64);

        $subject = mb_substr($topic !== '' ? 'Deposit & Withdrawal - ' . $topic : 'Deposit & Withdrawal Center', 0, 180);
        $body = $message . ($transaction !== '' ? "\n\nRelated transaction: " . $transaction : '');

        try {
            $case = app(SupportCaseService::class)->create($user, [
                'category' => $category,
                'subject' => $subject,
                'body' => mb_substr($body, 0, 10000),
                'priority' => 'normal',
            ]);
        } catch (Throwable $e) {
            report($e);

            return $this->failure('We could not send your message. Please try again in a moment.');
        }

        $reference = trim((string) ($case->public_reference ?? ''));

        return [
            'ok' => true,
            'id' => null,
            'message' => 'Thank you - your message was sent' . ($reference !== '' ? ' (reference ' . $reference . ')' : '') . '. Our team will reply as soon as possible.',
        ];
    }
}
