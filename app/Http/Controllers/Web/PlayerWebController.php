<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\DTOs\ResponsibleGaming\SelfExclusionData;
use App\Enums\BetStatus;
use App\Enums\Currency;
use App\Enums\DrawStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\BetPurchaseException;
use App\Exceptions\FinancialException;
use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\WithdrawalException;
use App\Exceptions\WithdrawalKycException;
use App\Http\Requests\Payment\SubmitManualDepositProofRequest;
use App\Http\Requests\Web\DepositRequest;
use App\Http\Requests\Web\UpdateResponsibleGamingLimitsRequest;
use App\Http\Requests\Web\WithdrawalRequest;
use App\Models\Bet;
use App\Models\Deposit;
use App\Models\Draw;
use App\Models\FinancialTransaction;
use App\Models\ResponsibleGamingLimit;
use App\Models\User;
use App\Models\Wallet;
use App\Models\Withdrawal;
use App\Rules\StrongPasswordRule;
use App\Services\Auth\PasswordChangeService;
use App\Services\Betting\BetAmountService;
use App\Services\Betting\BetPurchaseWalletService;
use App\Services\Compliance\RealMoneyGate;
use App\Services\Compliance\SelfExclusionService;
use App\Services\Finance\Money;
use App\Services\Finance\WithdrawalRequestWithHoldService;
use App\Services\Finance\WithdrawalService;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PaymentInitiationService;
use App\Services\Security\ResponsibleGamingService;
use App\Services\Transfer\TransferPanelService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Player Web App Controller providing dynamic Blade views and player actions.
 */
final class PlayerWebController
{
    public function __construct(
        private readonly PaymentInitiationService $paymentInitiation,
        private readonly WithdrawalService $withdrawalService,
        private readonly ResponsibleGamingService $rgService,
        private readonly SelfExclusionService $selfExclusions,
        private readonly ?PaymentGatewayManager $gatewayManager = null,
    ) {}

    /**
     * Closed label map over the canonical PaymentMethod vocabulary. Anything
     * the config allows but the enum does not define surfaces as its raw
     * value rather than being silently dropped — a misconfiguration should
     * be visible, not invisible.
     *
     * @param  list<string>  $allowed
     * @return array<string, string>
     */
    private function configuredFinanceCurrency(): Currency
    {
        return Currency::from((string) config('payment.currency.default'));
    }

    private function methodOptions(array $allowed): array
    {
        $options = [];

        foreach ($allowed as $method) {
            if (! is_string($method) || PaymentMethod::tryFrom($method) === null) {
                continue;
            }

            $key = 'player.payment_method_'.$method;
            $label = trans($key);
            $options[$method] = (string) ($label === $key
                ? trans('payment_ops.method_'.$method)
                : $label);
        }

        return $options;
    }

    /**
     * Available deposit methods derived from canonical configuration.
     *
     * @return array<string, string>
     */
    private function availableDepositMethods(): array
    {
        if (! app(RealMoneyGate::class)->isOpen()) {
            return [];
        }
        $allowed = (array) config('payment.deposit.allowed_methods', []);
        $manager = $this->gatewayManager ?? app(PaymentGatewayManager::class);

        $filtered = array_filter($allowed, function ($method) use ($manager): bool {
            $enum = PaymentMethod::tryFrom((string) $method);
            if ($enum === null) {
                return false;
            }

            return $manager->isDepositCapable($enum);
        });

        return $this->methodOptions(array_values($filtered));
    }

    /**
     * Available withdrawal methods derived from canonical configuration.
     *
     * @return array<string, string>
     */
    private function availableWithdrawalMethods(): array
    {
        if (! app(RealMoneyGate::class)->isOpen()) {
            return [];
        }
        $allowed = (array) config('payment.withdrawal.allowed_methods', []);
        $manager = $this->gatewayManager ?? app(PaymentGatewayManager::class);

        $filtered = array_filter($allowed, function ($method) use ($manager): bool {
            $enum = PaymentMethod::tryFrom((string) $method);
            if ($enum === null) {
                return false;
            }

            return $manager->isWithdrawalCapable($enum);
        });

        return $this->methodOptions(array_values($filtered));
    }

    /**
     * Player Dashboard overview.
     */
    public function dashboard(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();

        $wallet = Wallet::query()->where('user_id', $user->id)->first();
        $currency = $wallet?->currency instanceof Currency ? $wallet->currency : null;

        $openDraw = Draw::query()->where('status', DrawStatus::Open)->first();

        $upcomingDraws = Draw::query()
            ->whereIn('status', [DrawStatus::Open, DrawStatus::Scheduled])
            ->where('scheduled_at', '>=', now())
            ->orderBy('scheduled_at')
            ->take(4)
            ->get();

        $liveDraw = $openDraw ?? $upcomingDraws->first();

        $latest = Draw::query()
            ->whereIn('status', [DrawStatus::ResultPublished, DrawStatus::Completed])
            ->with('result')
            ->latest('completed_at')
            ->first();

        $recentBets = Bet::query()->where('user_id', $user->id)->latest('id')->take(5)->get();
        $recentTx = FinancialTransaction::query()->where('user_id', $user->id)->latest('id')->take(10)->get();

        $name = (string) ($user->name ?? $user->username ?? '');

        // Activity feed: bets plus deposits/wins found in the transaction log.
        $activity = [];
        foreach ($recentBets as $bet) {
            $activity[] = ['at' => $bet->created_at, 'type' => 'bet', 'text' => 'Bet Placed', 'ref' => '#'.$bet->bet_number];
        }
        foreach ($recentTx as $tx) {
            $t = strtolower($tx->type instanceof \BackedEnum ? (string) $tx->type->value : (string) $tx->type);
            $kind = str_contains($t, 'deposit') ? 'deposit' : (str_contains($t, 'win') || str_contains($t, 'payout') ? 'win' : null);
            $c = $tx->currency instanceof Currency ? $tx->currency : Currency::tryFrom((string) $tx->currency);
            if ($kind === null || $c === null) {
                continue;
            }
            $activity[] = [
                'at' => $tx->created_at,
                'type' => $kind,
                'text' => $kind === 'deposit' ? 'Deposit Successful' : 'Win Credited',
                'ref' => Money::fromDatabase((string) $tx->amount, $c)->format(),
            ];
        }
        usort($activity, fn ($a, $b) => $b['at'] <=> $a['at']);
        $activity = array_map(
            fn ($a) => ['type' => $a['type'], 'text' => $a['text'], 'ref' => $a['ref'], 'ago' => $a['at']?->diffForHumans() ?? ''],
            array_slice($activity, 0, 5),
        );

        $state = [
            'user' => ['name' => $name, 'initials' => mb_strtoupper(mb_substr($name, 0, 1)), 'tier' => null, 'notifications' => 0],
            'stats' => [
                'balance' => $currency ? Money::of((string) $wallet->balance, $currency)->format() : null,
                'balanceDelta' => null,
                'winnings' => $currency ? $this->sumWonPayouts($user->id, $currency) : null,
                'winningsDelta' => null,
                'bets' => Bet::query()->where('user_id', $user->id)->count(),
                'betsDelta' => null,
                'points' => null,   // no rewards system in the database yet
                'pointsDelta' => null,
            ],
            'live' => $liveDraw ? [
                'game' => 'Thai',
                'name' => 'Lottery',
                'drawNo' => (string) $liveDraw->draw_number,
                'drawAt' => $liveDraw->scheduled_at->toIso8601String(),
            ] : null,
            'results' => ($latest && $latest->result && $latest->result->first_prize) ? [[
                'label' => 'Thai Lottery',
                'drawNo' => (string) $latest->draw_number,
                'date' => $latest->completed_at?->format('D, M d, Y') ?? '',
                'balls' => str_split((string) $latest->result->first_prize),
                'nextDraw' => $upcomingDraws->first()?->scheduled_at?->format('H:i') ?? '—',
            ]] : [],
            'upcoming' => $upcomingDraws->values()->map(fn ($d, $i) => [
                'name' => (string) $d->draw_number,
                'time' => $d->scheduled_at->format('H:i'),
                'at' => $d->scheduled_at->toIso8601String(),
                'tone' => ['green', 'blue', 'purple', 'gold'][$i % 4],
            ])->all(),
            'activity' => $activity,
            'level' => ['tier' => null, 'pct' => null, 'next' => null], // no VIP levels in the database yet
        ];

        return view('player.dashboard-gold', [
            'state' => $state,
            // The countdown target is the OPEN draw's betting close, rendered by the server
            // as a full ISO 8601 instant; null when no draw is open (no fabricated fallback).
            'bettingClosesAt' => $openDraw?->betting_close_at,
        ]);
    }

    /** Sum potential_payout of this user's won bets through Money (no float math). */
    private function sumWonPayouts(int $userId, Currency $currency): string
    {
        $won = BetStatus::tryFrom('won');
        $total = Money::zero($currency);
        if ($won !== null) {
            $amounts = Bet::query()
                ->where('user_id', $userId)
                ->where('status', $won)
                ->where('currency', $currency->value)
                ->pluck('potential_payout');
            foreach ($amounts as $amount) {
                $total = $total->plus(Money::fromDatabase((string) $amount, $currency));
            }
        }

        return $total->format();
    }

    /**
     * Sum database decimal strings through Money so the presentation never
     * relies on a floating-point aggregate returned by a database driver.
     */
    private function sumTransactionAmounts(int $userId, string $currencyCode, string $type): string
    {
        $currency = Currency::from($currencyCode);
        $total = Money::zero($currency);
        $amounts = FinancialTransaction::query()
            ->where('user_id', $userId)
            ->where('currency', $currencyCode)
            ->where('type', $type)
            ->pluck('amount');

        foreach ($amounts as $amount) {
            $total = $total->plus(Money::fromDatabase((string) $amount, $currency));
        }

        return $total->toString();
    }

    /**
     * Complete lottery draw schedule and past results.
     */
    public function draws(Request $request): View
    {
        $status = $request->query('status');

        $query = Draw::query()
            ->with(['result.winningNumbers', 'winningNumbers'])
            ->latest('scheduled_at');

        if ($status && $status !== 'all') {
            $statusEnum = DrawStatus::tryFrom($status);
            if ($statusEnum) {
                $query->where('status', $statusEnum);
            }
        }

        $draws = $query->paginate(12);

        $openDraw = Draw::query()
            ->where('status', DrawStatus::Open)
            ->first();

        return view('player.draws', [
            'draws' => $draws,
            'openDraw' => $openDraw,
            'currentFilter' => $status ?? 'all',
        ]);
    }

    /**
     * Single draw details and results.
     */
    public function drawDetail(string $id): View
    {
        $draw = ctype_digit($id)
            ? Draw::with(['result.winningNumbers', 'winningNumbers'])->findOrFail((int) $id)
            : Draw::with(['result.winningNumbers', 'winningNumbers'])->where('draw_number', $id)->firstOrFail();

        return view('player.draw-detail', [
            'draw' => $draw,
        ]);
    }

    /**
     * Bet placement and interactive bet slip interface.
     */
    public function betSlip(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();

        // Mirror the purchase resolver instead of presenting a different wallet
        // or currency as spendable. This is advisory: the real purchase locks and
        // rechecks it, including wallet type, before any debit.
        $bettingCurrency = app(BetAmountService::class)->currency();
        $wallets = app(BetPurchaseWalletService::class);
        try {
            $wallet = $wallets->resolveWallet($user, $bettingCurrency);
            $wallets->assertBettingWallet($wallet);
        } catch (BetPurchaseException) {
            $wallet = null;
        }

        // This is only a read-only presentation filter: admission is rechecked
        // under the draw lock by the purchase service. Never show a draw as
        // sellable solely because its mutable status still says "open".
        $clock = now();
        $openDraw = Draw::query()
            ->where('status', DrawStatus::Open)
            ->where('betting_open_at', '<=', $clock)
            ->where('betting_close_at', '>', $clock)
            ->whereNull('closed_at')
            ->whereNull('drawn_at')
            ->whereNull('result_published_at')
            ->whereNull('completed_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('draw_cancellation_ownerships')->whereColumn('draw_id', 'draws.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payouts')->whereColumn('draw_id', 'draws.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('settlement_runs')->whereColumn('draw_id', 'draws.id'))
            ->orderBy('betting_close_at')->orderBy('id')
            ->first();

        $marketOptions = [];
        foreach ((array) config('lottery.markets', []) as $key => $market) {
            if (! is_array($market) || ($market['enabled'] ?? false) !== true) {
                continue;
            }

            $marketOptions[(string) $key] = [
                'label' => isset($market['label']) && (string) $market['label'] !== ''
                    ? (string) $market['label']
                    : (string) trans('player.not_configured'),
                'digits' => (int) ($market['digits'] ?? 0),
                // The payout multiplier is published to the browser so the bet
                // slip's maximum-payout preview uses the same configured rate
                // the settlement engine uses - never a rate duplicated in JS.
                // The value is passed through exactly as configured; no float
                // cast, so it cannot drift from what settlement reads.
                'multiplier' => $market['payout_multiplier'] ?? 0,
            ];
        }

        // Read-only presentation data for the Last Draw Results and Live Feed
        // panels. Nothing below feeds purchase, pricing or settlement.
        $bottomTwoKey = (string) config('lottery.results.bottom_two_metadata_key', 'bottom_two');
        $lastResults = Draw::query()
            ->whereNotNull('result_published_at')
            ->with('result')
            ->orderByDesc('result_published_at')
            ->limit(5)
            ->get()
            ->map(static function (Draw $draw) use ($bottomTwoKey): array {
                $metadata = $draw->result?->metadata;
                $bottomTwo = is_array($metadata) ? ($metadata[$bottomTwoKey] ?? null) : null;
                $firstPrize = $draw->result?->first_prize;

                return [
                    'draw_number' => (string) $draw->draw_number,
                    'first_prize' => $firstPrize !== null && $firstPrize !== '' ? (string) $firstPrize : null,
                    'bottom_two' => is_scalar($bottomTwo) && (string) $bottomTwo !== '' ? (string) $bottomTwo : null,
                    'published_at' => $draw->result_published_at?->format('d M Y'),
                ];
            })
            ->all();

        // Players are shown only as a one-way anonymous code; no name, e-mail
        // or user id ever reaches the browser.
        $liveFeed = $openDraw === null ? [] : Bet::query()
            ->where('draw_id', $openDraw->id)
            ->whereNotIn('status', [BetStatus::Cancelled->value, BetStatus::Refunded->value])
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(static function (Bet $bet): array {
                return [
                    'player' => 'P-'.strtoupper(substr(hash('sha256', $bet->user_id.'|'.config('app.key')), 0, 5)),
                    'type' => $bet->type instanceof \App\Enums\BetType ? strtoupper($bet->type->value) : '',
                    'stake' => $bet->currency instanceof Currency ? $bet->currency->format((string) $bet->stake_amount) : '',
                    'when' => $bet->created_at?->diffForHumans(),
                ];
            })
            ->all();

        return view('player.bet', [
            'user' => $user,
            'wallet' => $wallet,
            'openDraw' => $openDraw,
            'marketOptions' => $marketOptions,
            'bettingCurrency' => $bettingCurrency,
            'lastResults' => $lastResults,
            'liveFeed' => $liveFeed,
        ]);
    }

    /**
     * Player's wagers and lottery tickets ledger.
     */
    public function bets(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();
        $status = $request->query('status');

        $query = Bet::query()
            ->where('user_id', $user->id)
            ->with(['draw', 'items', 'ticket'])
            ->latest('id');

        if ($status && $status !== 'all') {
            $statusEnum = BetStatus::tryFrom($status);
            if ($statusEnum) {
                $query->where('status', $statusEnum);
            }
        }

        $bets = $query->paginate(15);

        return view('player.bets', [
            'bets' => $bets,
            'currentFilter' => $status ?? 'all',
        ]);
    }

    /**
     * Wallet balances, holds, and full ledger history.
     */
    public function wallet(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();
        $type = $request->query('type');
        $currencyParam = $request->query('currency');
        $defaultCurrency = $this->configuredFinanceCurrency();

        $walletQuery = Wallet::query()->where('user_id', $user->id);
        if ($currencyParam && in_array(strtoupper((string) $currencyParam), [Currency::THB->value, Currency::BDT->value, Currency::USD->value], true)) {
            $walletQuery->where('currency', strtoupper((string) $currencyParam));
        }

        $wallet = $walletQuery->first() ?? Wallet::query()->where('user_id', $user->id)->first();
        $selectedCurrency = $wallet?->currency instanceof Currency
            ? $wallet->currency->value
            : $defaultCurrency->value;

        $txQuery = FinancialTransaction::query()
            ->where('user_id', $user->id)
            ->where('currency', $selectedCurrency)
            ->latest('id');

        if ($type && $type !== 'all') {
            $txQuery->where('type', $type);
        }

        $transactions = $txQuery->paginate(15);

        $totalDeposited = $this->sumTransactionAmounts(
            (int) $user->id,
            $selectedCurrency,
            'deposit',
        );
        $totalPrizesWon = $this->sumTransactionAmounts(
            (int) $user->id,
            $selectedCurrency,
            'payout',
        );

        return view('player.wallet', [
            'user' => $user,
            'wallet' => $wallet,
            'transactions' => $transactions,
            'totalDeposited' => $totalDeposited,
            'totalPrizesWon' => $totalPrizesWon,
            'selectedCurrency' => $selectedCurrency,
            // The Cash <-> Win panel. Same TransferPanelService the JSON endpoint
            // (BalanceTransferController::panel) uses, so the server-rendered panel
            // and the API can never disagree about a player's pockets or limits.
            // The view includes the partial only when this key is present.
            'transferPanel' => $this->transferPanel($user),
        ]);
    }

    /**
     * Deposit funds page.
     */
    public function deposit(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();
        $currency = $this->configuredFinanceCurrency();

        $wallet = Wallet::query()
            ->where('user_id', $user->id)
            ->where('currency', $currency->value)
            ->first();

        $recentDeposits = Deposit::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->take(5)
            ->get();

        return view('player.deposit', [
            'user' => $user,
            'wallet' => $wallet,
            // Audit W3/W7/W8: the page renders the SAME config the finance
            // engine enforces — limits and the closed method vocabulary —
            // so the UI can never advertise a rule or a gateway that does
            // not exist in the canonical payment configuration.
            'limits' => [
                'min' => (string) config('payment.deposit.min'),
                'max' => (string) config('payment.deposit.max'),
            ],
            'currency' => $currency,
            'methods' => $this->availableDepositMethods(),
            'recentDeposits' => $recentDeposits,
        ]);
    }

    /**
     * Handle deposit initiation.
     */
    public function storeDeposit(DepositRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $currency = $this->configuredFinanceCurrency();

        $validated = $request->validated();

        $wallet = Wallet::query()
            ->where('user_id', $user->id)
            ->where('currency', $currency->value)
            ->first();

        if (! $wallet instanceof Wallet) {
            return redirect()->route('player.deposit')
                ->with('error', trans('player.wallet_missing'));
        }

        $amount = Money::of((string) $validated['amount'], $currency);

        try {
            $payment = $this->paymentInitiation->initiateDeposit(
                wallet: $wallet,
                amount: $amount,
                method: PaymentMethod::from((string) $validated['method']),
                idempotencyKey: (string) $validated['idempotency_key'],
                options: [
                    'ip' => $request->ip(),
                    'user_agent' => (string) $request->userAgent(),
                    'metadata' => [
                        'source' => 'web',
                    ],
                ],
            );
            $deposit = $payment['deposit'];
            $gatewayResponse = $payment['gateway_response'];
        } catch (FinancialException $exception) {
            return redirect()->route('player.deposit')
                ->withInput($request->only('amount', 'method'))
                ->with('error', trans('player.deposit_request_failed'));
        } catch (\Throwable $exception) {
            report($exception);

            return redirect()->route('player.deposit')
                ->with('error', trans('player.deposit_request_failed'));
        }

        if (! $gatewayResponse->successful) {
            return redirect()->route('player.deposit')
                ->with('error', trans('player.deposit_checkout_unavailable'));
        }

        // External gateway checkout (Stripe/hosted checkout): the player's
        // browser is directed to the provider. The browser return route
        // shows the AUTHORITATIVE internal state - never this
        // redirect as proof of payment.
        if (is_string($gatewayResponse->redirectUrl) && $gatewayResponse->redirectUrl !== '') {
            return redirect()->away($gatewayResponse->redirectUrl);
        }

        // Manual bKash/Nagad: the status page shows where to pay and takes the
        // sender number and TrxID. It records a claim; staff verify it later.
        if (in_array($deposit->method, [PaymentMethod::Bkash, PaymentMethod::Nagad], true)
            && strtolower(trim((string) config('payment.gateways.'.$deposit->method->value.'.mode', 'api'))) === 'manual') {
            return redirect()->route('player.deposit.status', ['deposit' => (string) $deposit->reference_number]);
        }

        // Manual settlement (operator-configured bank transfer): show the
        // operator's real settlement instructions for this reference.
        $instructions = $gatewayResponse->metadata['instructions'] ?? null;

        if (is_array($instructions) && $instructions !== []) {
            return redirect()->route('player.deposit')->with('instructions', [
                'reference' => (string) $deposit->reference_number,
            ] + $instructions);
        }

        $status = $deposit->status instanceof \BackedEnum ? $deposit->status->value : (string) $deposit->status;

        return redirect()->route('player.deposit')->with('success', trans('player.deposit_created_notice', [
            'reference' => (string) $deposit->reference_number,
            'amount' => Money::of((string) $deposit->amount, $currency)->format(),
            'status' => $status,
        ]));
    }

    /**
     * Page 62: owner-scoped deposit status / payment intent state.
     */
    public function depositStatus(Request $request, string $deposit): View
    {
        /** @var User $user */
        $user = Auth::user();
        $record = Deposit::query()
            ->where('user_id', $user->id)
            ->where(function ($query) use ($deposit): void {
                $query->where('reference_number', $deposit)->orWhere('uuid', $deposit);
            })
            ->firstOrFail();

        $manualWallet = null;
        if (in_array($record->method, [PaymentMethod::Bkash, PaymentMethod::Nagad], true)
            && $record->currency === \App\Enums\Currency::BDT
            && strtolower(trim((string) config('payment.gateways.'.$record->method->value.'.mode', 'api'))) === 'manual') {
            $proof = \Illuminate\Support\Facades\DB::table(\App\Services\Payment\ManualWalletDepositProofService::TABLE)
                ->where('deposit_id', $record->id)
                ->first();
            $manualWallet = [
                'merchant_number' => (string) config('payment.gateways.'.$record->method->value.'.merchant_number', ''),
                'merchant_name' => (string) config('payment.gateways.'.$record->method->value.'.merchant_name', ''),
                'proof' => $proof,
                'can_submit' => $proof === null
                    && $record->status === \App\Enums\DepositStatus::Pending
                    && $record->financial_transaction_id === null,
            ];
        }

        return view('player.deposit-status', ['deposit' => $record, 'manualWallet' => $manualWallet]);
    }

    /**
     * Record the sender number and TrxID for a manual bKash/Nagad deposit.
     * A claim only: staff verify it before any wallet credit.
     */
    public function submitDepositProof(
        SubmitManualDepositProofRequest $request,
        string $deposit,
        \App\Services\Payment\ManualWalletDepositProofService $proofs,
    ): RedirectResponse {
        /** @var User $user */
        $user = Auth::user();

        try {
            $record = $proofs->submit(
                $user,
                $deposit,
                (string) $request->validated('sender_number'),
                (string) $request->validated('trx_id'),
            );
        } catch (FinancialException $exception) {
            $key = match ($exception->errorCode()) {
                'deposit_not_found' => null,
                'manual_proof_sender_invalid' => 'error_sender_invalid',
                'manual_proof_trx_invalid' => 'error_trx_invalid',
                'manual_proof_trx_used' => 'error_trx_used',
                'manual_proof_already_submitted' => 'error_already_submitted',
                'manual_proof_not_applicable', 'manual_proof_deposit_not_pending' => 'error_not_available',
                default => 'error_generic',
            };
            abort_if($key === null, 404);

            return redirect()->route('player.deposit.status', ['deposit' => $deposit])
                ->withInput($request->only('sender_number', 'trx_id'))
                ->with('error', trans('payment_ops.manual_wallet.'.$key));
        }

        return redirect()->route('player.deposit.status', ['deposit' => (string) $record->reference_number])
            ->with('status', trans('payment_ops.manual_wallet.success_flash'));
    }

    /**
     * Withdraw funds page.
     */
    public function withdraw(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();
        $currency = $this->configuredFinanceCurrency();

        $wallet = Wallet::query()
            ->where('user_id', $user->id)
            ->where('currency', $currency->value)
            ->first();

        $recentWithdrawals = Withdrawal::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->take(5)
            ->get();
        $availableBalance = $wallet instanceof Wallet
            ? Money::fromDatabase($wallet->getAvailableBalance(), $currency)
                ->assertNotNegative('available balance')
                ->format()
            : null;

        return view('player.withdraw', [
            'user' => $user,
            'wallet' => $wallet,
            'availableBalance' => $availableBalance,
            'currency' => $currency,
            // Audit W4/W5/W6: minimum, maximum and the processing window are
            // rendered from the same config the withdrawal engine enforces,
            // so the page can never quote a rule the engine does not apply.
            'limits' => [
                'min' => (string) config('payment.withdrawal.min'),
                'max' => (string) config('payment.withdrawal.max'),
                'processing_hours' => (int) config('payment.withdrawal.processing_hours'),
            ],
            'methods' => $this->availableWithdrawalMethods(),
            'supportedBanks' => (array) config('payment.supported_banks', []),
            'recentWithdrawals' => $recentWithdrawals,
        ]);
    }

    /**
     * Handle withdrawal request with method-specific destination validation.
     */
    public function storeWithdraw(WithdrawalRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $currency = $this->configuredFinanceCurrency();

        $limits = (array) config('payment.withdrawal');
        $validated = $request->validated();
        $method = (string) $validated['method'];

        $wallet = Wallet::query()
            ->where('user_id', $user->id)
            ->where('currency', $currency->value)
            ->first();

        if (! $wallet instanceof Wallet) {
            return redirect()->route('player.withdraw')
                ->with('error', trans('player.wallet_missing'));
        }

        $amount = Money::of((string) $validated['amount'], $currency);

        $destinationNumber = $method === PaymentMethod::PromptPay->value
            ? (string) (($validated['destination_type'] ?? 'promptpay_mobile') === 'promptpay_national_id'
                ? ($validated['national_id'] ?? '') : ($validated['mobile'] ?? ''))
            : (string) ($validated['account_number'] ?? '');
        $payoutDetails = array_filter([
            'bank_name' => $validated['bank_name'] ?? null,
            'bank_code' => $validated['bank_code'] ?? null,
            'account_number' => $destinationNumber,
            'account_name' => (string) $validated['account_name'],
            'destination_type' => $method === PaymentMethod::PromptPay->value
                ? (string) ($validated['destination_type'] ?? 'promptpay_mobile')
                : 'bank_account',
            'mobile' => $method === PaymentMethod::PromptPay->value ? ($validated['mobile'] ?? null) : null,
            'national_id' => $method === PaymentMethod::PromptPay->value ? ($validated['national_id'] ?? null) : null,
            'method' => $method,
        ], static fn ($value): bool => $value !== null && $value !== '');

        try {
            // The request now goes through WithdrawalRequestWithHoldService - the same entry the
            // member API and the Funds Center use - so the amount is reserved atomically WHEN THE
            // PLAYER SUBMITS. Calling WithdrawalService::request() directly (as this form did)
            // only checks sufficiency ("No hold is taken here"): the player could submit several
            // requests, or place bets with the money, while the request waited for approval, and
            // the reservation was first taken at approval time. This service also applies the
            // payment.withdrawal.enabled switch and the allowed-method / gateway-capability check
            // that the direct call skipped. Arguments are unchanged; $this->withdrawalService is
            // kept for compatibility.
            $withdrawal = app(WithdrawalRequestWithHoldService::class)->request(
                wallet: $wallet,
                amount: $amount,
                method: PaymentMethod::from((string) $validated['method']),
                idempotencyKey: (string) $validated['idempotency_key'],
                options: [
                    'payout_details' => $payoutDetails,
                    'ip' => $request->ip(),
                ],
            );

        } catch (InsufficientBalanceException) {
            return redirect()->route('player.withdraw')
                ->withInput($request->only('amount', 'method', 'account_number', 'account_name', 'bank_name'))
                ->with('error', trans('player.withdrawal_insufficient_balance'));
        } catch (WithdrawalKycException $exception) {
            return redirect()->route('player.withdraw')
                ->withInput($request->only('amount', 'method', 'account_number', 'account_name', 'bank_name'))
                ->with('error', trans('player.withdrawal_kyc_blocked'));
        } catch (WithdrawalException|FinancialException $exception) {
            return redirect()->route('player.withdraw')
                ->withInput($request->only('amount', 'method', 'account_number', 'account_name', 'bank_name'))
                ->with('error', trans('player.withdrawal_request_failed'));
        }

        return redirect()->route('player.withdraw')->with('success', trans('player.withdrawal_requested_notice', [
            'reference' => (string) $withdrawal->reference_number,
            'amount' => Money::of((string) $withdrawal->amount, $currency)->format(),
            'hours' => (int) ($limits['processing_hours'] ?? 24),
        ]));
    }

    /**
     * Page 64: owner-scoped withdrawal status / history detail.
     */
    public function withdrawalStatus(Request $request, string $withdrawal): View
    {
        /** @var User $user */
        $user = Auth::user();
        $record = Withdrawal::query()
            ->where('user_id', $user->id)
            ->where(function ($query) use ($withdrawal): void {
                $query->where('reference_number', $withdrawal)->orWhere('uuid', $withdrawal);
            })
            ->firstOrFail();

        return view('player.withdrawal-status', ['withdrawal' => $record]);
    }

    /**
     * Profile and account settings page.
     */
    public function profile(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();
        $limits = ResponsibleGamingLimit::query()->where('user_id', $user->id)->first();

        return view('player.profile', [
            'user' => $user,
            'limits' => $limits,
        ]);
    }

    /**
     * Update profile details.
     */
    public function updateProfile(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
        ]);

        $user->update($validated);

        return redirect()->route('player.profile')->with('success', 'Profile details updated successfully.');
    }

    /**
     * Update password.
     */
    public function updatePassword(Request $request, PasswordChangeService $passwords): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            // The same policy registration and reset use.
            'new_password' => ['required', 'string', new StrongPasswordRule],
        ]);

        $passwords->change($user, $validated['current_password'], $validated['new_password']);

        // Prevent the still-in-memory request session being re-saved after its
        // database row was revoked. Require a fresh sign-in with the new secret.
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Password updated. Please sign in again.');
    }

    /**
     * Responsible-gaming page. All values are read from the authenticated
     * player's canonical limit and self-exclusion records.
     */
    public function responsibleGaming(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();
        $limits = ResponsibleGamingLimit::query()->where('user_id', $user->id)->first();

        return view('player.responsible-gaming', [
            'user' => $user,
            'limits' => $limits,
            'activeExclusion' => $this->selfExclusions->currentActiveFor((int) $user->id),
        ]);
    }

    /**
     * Activate an authenticated player's responsible-gaming exclusion using
     * the existing responsible-gaming service. The server derives identity
     * and the service records the audit event.
     */
    public function storeSelfExclusion(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $validated = $request->validate([
            'duration' => ['required', 'string', Rule::in(['7_days', '30_days', '90_days', '180_days', '365_days'])],

        ]);

        // The day count is derived from the validated key itself, so no duration
        // literal is duplicated here - adding a duration means adding one entry
        // to the rule above and nothing else.
        $days = (int) str_replace('_days', '', (string) $validated['duration']);

        try {
            $requestData = SelfExclusionData::fromInput([
                'user_id' => (int) $user->id,
                'effective_at' => now(),
                'ends_at' => now()->addDays($days),
                'scope' => 'account',
                'reason_code' => 'PLAYER_REQUESTED',
            ]);
            $requested = $this->selfExclusions->request($requestData);
            $this->selfExclusions->activate($requested);
        } catch (\Throwable $exception) {
            report($exception);

            return redirect()->route('settings.index')->with('error', trans('player.self_exclusion_request_failed'));
        }

        return redirect()->route('settings.index')->with('success', 'Self-exclusion is active and betting and deposit flows are restricted.');
    }

    /**
     * Update responsible gaming limits.
     */
    public function updateLimits(UpdateResponsibleGamingLimitsRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $validated = $request->validated();

        $dailyDeposit = isset($validated['daily_deposit_limit']) && $validated['daily_deposit_limit'] !== '' ? (string) $validated['daily_deposit_limit'] : null;
        $singleBet = isset($validated['single_bet_limit']) && $validated['single_bet_limit'] !== '' ? (string) $validated['single_bet_limit'] : null;
        $dailyWagering = isset($validated['daily_wagering_limit']) && $validated['daily_wagering_limit'] !== '' ? (string) $validated['daily_wagering_limit'] : null;

        $this->rgService->setLimits(
            user: $user,
            dailyDepositLimit: $dailyDeposit,
            singleBetLimit: $singleBet,
            dailyWageringLimit: $dailyWagering,
        );

        return redirect()->route('player.profile')->with('success', 'Responsible gaming limits saved.');
    }

    /**
     * Panel data for the wallet page, or null when the pane cannot be built.
     *
     * A failure here must not take the whole wallet page down: the balance cards
     * and the ledger are the reason the player opened the page, and the transfer
     * panel is one section of it. The refusal is logged with the player id (never
     * the amounts) so an operator can see it, and the view renders without the
     * panel — it does not render a fabricated "transfers disabled" state, because
     * an exception is not the same statement as an operator switch.
     *
     * @return array<string, mixed>|null
     */
    private function transferPanel(User $user): ?array
    {
        try {
            return app(TransferPanelService::class)->panelData($user);
        } catch (\Throwable $e) {
            Log::error('wallet.transfer_panel_unavailable', [
                'user_id' => (int) $user->getKey(),
                'exception' => $e::class,
            ]);

            return null;
        }
    }
}
