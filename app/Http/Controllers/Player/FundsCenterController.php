<?php

declare(strict_types=1);

namespace App\Http\Controllers\Player;

use App\Http\Controllers\Controller;
use App\Support\FundsCenter\FundsCenterData;
use App\Support\FundsCenter\FundsView;
use App\Support\FundsCenter\LiveFundsCenterData;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Deposit & Withdrawal Center - every page of the center.
 *
 * The controller only reads the request, validates it and hands the page data from the data layer to the view.
 * The data layer is chosen by config('funds_center.driver'):
 *   live   (default) App\Support\FundsCenter\LiveFundsCenterData - your real backend
 *   sample           App\Support\FundsCenter\FundsCenterData     - the design sample (saves nothing)
 *
 *   index ............ player.funds.index                 hub
 *   depositMethod .... player.funds.deposit.method        Bank Transfer / PromptPay / TrueMoney / Crypto Deposit / QR Payment
 *   depositAmount .... player.funds.deposit.amount        Deposit Amount Selection
 *   depositStart ..... player.funds.deposit.start         (POST) creates / re-opens the deposit, then redirects to its payment page
 *   depositPayment ... player.funds.deposit.payment       Payment Details & Slip Verification  (+ POST deposit.submit)
 *   withdrawMethods .. player.funds.withdraw.methods      Withdrawal Methods
 *   withdrawAccounts . player.funds.withdraw.accounts     Bank Account Selection               (+ POST withdraw.accounts.store)
 *   withdrawRequest .. player.funds.withdraw.request      Withdrawal Request                   (+ POST withdraw.submit)
 *   history .......... player.funds.history(.show)        Transaction History & Status
 *   info ............. player.funds.info                  Processing Information
 *   support .......... player.funds.support               Secure Payment & 24/7 Support        (+ POST support.send)
 *   state ............ player.funds.state                 the hub state as JSON (optional live refresh)
 *
 * Live mode in short: "Proceed to Deposit" is a POST (CSRF-protected, double-submit safe) that creates the real
 * deposit and redirects to ?ref=<reference>; that page is then rebuilt from the stored deposit on every visit.
 */
final class FundsCenterController extends Controller
{
    /** deposit method key => view of its own page */
    private const METHOD_VIEWS = [
        'bank-transfer' => 'player.funds.deposit-bank-transfer',
        'promptpay' => 'player.funds.deposit-promptpay',
        'truemoney' => 'player.funds.deposit-truemoney',
        'crypto' => 'player.funds.deposit-crypto',
        'qr-payment' => 'player.funds.deposit-qr-payment',
    ];

    private readonly FundsCenterData $data;

    public function __construct()
    {
        // Nothing here touches the session or the signed-in player (a controller is built before the middleware runs);
        // the live data layer reads them lazily. Do not bind it as a singleton: it keeps a per-request memo.
        $this->data = config('funds_center.driver', 'live') === 'sample'
            ? app(FundsCenterData::class)
            : app(LiveFundsCenterData::class);
    }

    /* ------------------------------------------------------------------ hub */

    public function index(): View
    {
        return view('player.funds-center', ['state' => $this->data->hub(), 'endpoint' => '']);
    }

    /** same state as JSON: set @section('endpoint', route('player.funds.state')) in the hub view to refresh it live */
    public function state(): JsonResponse
    {
        return response()->json($this->data->hub());
    }

    /* ------------------------------------------------------------------ deposit */

    public function depositMethod(string $method): View
    {
        $page = $this->data->depositMethod($method);
        abort_if($page === null || ! isset(self::METHOD_VIEWS[$method]), 404);

        return view(self::METHOD_VIEWS[$method], ['state' => $this->data->shell(), 'page' => $page]);
    }

    public function depositAmount(Request $request): View
    {
        $amount = $this->number($request->query('amount'));
        $method = $this->key($request->query('method'));

        return view('player.funds.deposit-amount', ['state' => $this->data->shell(), 'page' => $this->data->depositAmount($method, $amount)]);
    }

    /**
     * "Proceed to Deposit" (hub, amount page and method pages post here).
     * Bank transfer / PromptPay: the real deposit is created (or the player's open one re-used) and the browser is sent
     * to its payment page.  TrueMoney (and every method of the sample driver) needs no stored deposit and goes straight
     * to the page with ?method=&amount=.
     */
    public function depositStart(Request $request): RedirectResponse
    {
        $request->merge(['amount' => str_replace(',', '', trim((string) $request->input('amount')))]);
        $validator = Validator::make($request->all(), [
            'method' => ['required', Rule::in($this->data->depositMethodKeys())],
            'amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'nonce' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
        ], [
            'method.required' => 'Choose a payment method.',
            'method.in' => 'This deposit method is not available right now. Please choose another one.',
            'amount.required' => 'Enter an amount.',
            'amount.regex' => 'Enter a valid amount (digits, with at most two decimals).',
        ]);
        if ($validator->fails()) {
            // not back(): the form may be the hub, which has no place to show a message - the amount page has
            return redirect()->route('player.funds.deposit.amount', array_filter([
                'method' => $this->key($request->input('method')),
                'amount' => $this->number($request->input('amount')),
            ], static fn (mixed $value): bool => $value !== null))->withErrors($validator);
        }
        $input = $validator->validated();

        $method = (string) $input['method'];
        $amount = (float) $input['amount'];
        $methodPage = $this->data->depositMethod($method);
        abort_if($methodPage === null, 404);

        $back = redirect()->route('player.funds.deposit.amount', ['method' => $method, 'amount' => $input['amount']]);
        if (($limit = $this->limitError($methodPage['method'], $amount)) !== null) {
            return $back->withErrors(['amount' => $limit]);
        }

        if (! $this->data->startsStoredDeposit($method)) {
            return redirect()->route('player.funds.deposit.payment', ['method' => $method, 'amount' => $input['amount']]);
        }

        $result = $this->data->startDeposit($method, $amount, isset($input['nonce']) ? (string) $input['nonce'] : null);
        if (! $result['ok'] || empty($result['reference'])) {
            return $back->withErrors(['amount' => $result['message'] !== '' ? $result['message'] : 'The deposit could not be started. Please try again.']);
        }

        return redirect()->route('player.funds.deposit.payment', ['ref' => $result['reference']]);
    }

    public function depositPayment(Request $request): View|RedirectResponse|Response
    {
        $reference = $this->reference($request->query('ref'));
        if ($reference !== null) {
            return $this->storedDepositPayment($reference);
        }

        $method = $this->key($request->query('method'));
        $amount = $this->number($request->query('amount'));

        if ($method === null && $amount === null) {
            return redirect()->route('player.funds.deposit.amount'); // e.g. the "Payment Details" label of the hub
        }
        if ($method === null || ! in_array($method, $this->data->depositMethodKeys(), true) || $amount === null) {
            return redirect()->route('player.funds.deposit.amount', array_filter(['method' => $method, 'amount' => $amount]))
                ->withErrors(['amount' => 'Choose a method and an amount first.']);
        }

        $page = $this->data->depositPayment($method, $amount);
        if ($page === null) {
            // live mode: bank transfer / PromptPay have no page without a stored deposit - it is created by "Proceed to Deposit"
            if ($this->data->startsStoredDeposit($method) || $this->data->paymentError() !== null) {
                return redirect()->route('player.funds.deposit.amount', ['method' => $method, 'amount' => $amount])
                    ->withErrors(['amount' => $this->data->paymentError() ?? 'Press "Proceed to Deposit" to create your payment.']);
            }
            abort(404);
        }
        $limit = $this->limitError($page['method'], $amount);
        if ($limit !== null) {
            return redirect()->route('player.funds.deposit.amount', ['method' => $method, 'amount' => $amount])->withErrors(['amount' => $limit]);
        }

        return view('player.funds.deposit-payment', ['state' => $this->data->shell(), 'page' => $page]);
    }

    /** the payment page of one of the player's own stored deposits (live mode) */
    private function storedDepositPayment(string $reference): Response|RedirectResponse
    {
        $deposit = $this->data->openDepositState($reference);
        if ($deposit === null) {
            return redirect()->route('player.funds.deposit.amount')
                ->withErrors(['amount' => 'We could not find that deposit. Please start a new one.']);
        }
        if ($deposit['status'] !== 'pending') {
            return redirect()->route('player.funds.history.show', ['id' => $deposit['id']])
                ->with('fp_flash', ['type' => 'ok', 'text' => 'This deposit is no longer waiting for a payment. Here is its status.']);
        }

        $page = $this->data->depositPayment(null, null, $reference);
        if ($page === null) {
            return redirect()->route('player.funds.deposit.amount')
                ->withErrors(['amount' => $this->data->paymentError() ?? 'This payment page could not be opened. Please start a new deposit.']);
        }

        // the page holds the payment QR / bank details of one player: it is never cached
        return response()->view('player.funds.deposit-payment', ['state' => $this->data->shell(), 'page' => $page])
            ->header('Cache-Control', 'no-store, private');
    }

    public function depositSubmit(Request $request): RedirectResponse
    {
        $slipMimes = $this->data::slipMimes();
        $slipRules = ['nullable', 'file', 'mimes:' . $slipMimes, 'max:' . $this->data::slipMaxKb()];
        if (! str_contains($slipMimes, 'pdf')) {
            $slipRules[] = 'image';
        }

        $input = $request->validate([
            'method' => ['required', Rule::in($this->data->depositMethodKeys())],
            'amount' => ['required', 'numeric', 'gt:0'],
            'reference' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'voucher' => ['nullable', 'string', 'max:300'],
            'slip' => $slipRules,
            'txid' => ['nullable', 'string', 'max:160'],
            'sent_at' => ['nullable', 'date'],
            'sender_last4' => ['nullable', 'digits:4'],
            'coin' => ['nullable', 'string', 'max:12'],
            'network' => ['nullable', 'string', 'max:12'],
        ]);

        $methodPage = $this->data->depositMethod($input['method']);
        abort_if($methodPage === null, 404);
        $proof = $methodPage['method']['proof'];
        $reference = trim((string) ($input['reference'] ?? ''));

        // a voucher link is a bearer value: it is never flashed back into the session
        $back = ($reference !== ''
            ? redirect()->route('player.funds.deposit.payment', ['ref' => $reference])
            : redirect()->route('player.funds.deposit.payment', ['method' => $input['method'], 'amount' => $input['amount']])
        )->withInput($request->except(['voucher', 'slip']));

        if ($reference === '') {
            if ($this->data->startsStoredDeposit($input['method'])) {
                return redirect()->route('player.funds.deposit.amount', ['method' => $input['method'], 'amount' => $input['amount']])
                    ->withErrors(['amount' => 'Press "Proceed to Deposit" first to create your payment.']);
            }
            if (($limit = $this->limitError($methodPage['method'], (float) $input['amount'])) !== null) {
                return $back->withErrors(['amount' => $limit]);
            }
        }
        if ($proof === 'slip' && ! $request->hasFile('slip')) {
            return $back->withErrors(['slip' => 'Please upload your transfer slip.']);
        }
        if ($proof === 'txid' && trim((string) ($input['txid'] ?? '')) === '') {
            return $back->withErrors(['txid' => 'Please paste the transaction hash (TXID) of your transfer.']);
        }
        if ($proof === 'voucher' && trim((string) ($input['voucher'] ?? '')) === '') {
            return $back->withErrors(['voucher' => 'Paste your TrueMoney gift voucher link.']);
        }

        return $this->done($this->data->createDeposit($input, $request->file('slip')), $back);
    }

    /* ------------------------------------------------------------------ withdrawal */

    public function withdrawMethods(Request $request): View
    {
        return view('player.funds.withdraw-methods', ['state' => $this->data->shell(), 'page' => $this->data->withdrawMethods($this->key($request->query('method')))]);
    }

    public function withdrawAccounts(Request $request): View|RedirectResponse
    {
        $page = $this->data->withdrawAccounts($this->key($request->query('method')), $this->key($request->query('account')));
        if ($page === null) {
            return $this->noWithdrawalPage();
        }

        return view('player.funds.withdraw-accounts', ['state' => $this->data->shell(), 'page' => $page]);
    }

    public function withdrawAccountStore(Request $request): RedirectResponse
    {
        $method = $this->key($request->input('method'));
        $page = $method === null ? null : $this->data->withdrawAccounts($method, null);
        abort_if($page === null, 404);

        $rules = ['method' => ['required', Rule::in($this->data->withdrawMethodKeys())], 'default' => ['nullable', 'boolean']];
        foreach ($page['fields'] as $f) {
            $rule = [str_contains(strtolower((string) $f['label']), 'optional') ? 'nullable' : 'required', 'string', 'max:120'];
            if (($f['type'] ?? '') === 'select') {
                $options = isset($f['options']) ? (array) $f['options'] : ($f['name'] === 'bank' ? $page['banks'] : []);
                if ($options !== []) {
                    $rule[] = Rule::in($options);
                }
            }
            if (! empty($f['pattern'])) {
                $rule[] = 'regex:/^' . str_replace('/', '\/', (string) $f['pattern']) . '$/';
            }
            $rules[$f['name']] = $rule;
        }
        $input = $request->validate($rules);
        $result = $this->data->saveBankAccount($input);

        $route = ['method' => $method];
        if ($result['ok'] && ! empty($result['id'])) {
            $route['account'] = $result['id'];
        }

        return redirect()->route('player.funds.withdraw.accounts', $route)
            ->with('fp_flash', ['type' => $result['ok'] ? 'ok' : 'err', 'text' => $result['message']]);
    }

    public function withdrawRequest(Request $request): View|RedirectResponse
    {
        $method = $this->key($request->query('method'));
        $page = $this->data->withdrawRequest($method, $this->key($request->query('account')), $this->number($request->query('amount')));
        if ($page === null) {
            return $this->noWithdrawalPage();
        }

        if ($page['account'] === null) {
            return redirect()->route('player.funds.withdraw.accounts', ['method' => $page['method']['key']])
                ->withErrors(['account' => 'Choose or add a ' . strtolower((string) $page['method']['account_hint']) . ' first.']);
        }

        return view('player.funds.withdraw-request', ['state' => $this->data->shell(), 'page' => $page]);
    }

    public function withdrawSubmit(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'method' => ['required', Rule::in($this->data->withdrawMethodKeys())],
            'account' => ['required', 'string', 'max:64'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'pin' => ['nullable', 'digits_between:4,6'],
            'nonce' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'confirm' => ['accepted'],
        ], [
            'confirm.accepted' => 'Please confirm that the details are correct.',
        ]);

        $page = $this->data->withdrawRequest($input['method'], $input['account'], (float) $input['amount']);
        abort_if($page === null, 404);
        $back = redirect()->route('player.funds.withdraw.request', ['method' => $input['method'], 'account' => $input['account'], 'amount' => $input['amount']])->withInput($request->except('pin'));

        $amount = (float) $input['amount'];
        $min = (float) $page['method']['min'];
        if ($amount < $min || $amount > $page['max']) {
            return $back->withErrors(['amount' => 'Enter an amount between ' . $this->amountText($min) . ' and ' . $this->amountText((float) $page['max']) . '.']);
        }
        if ($page['account'] === null || (string) $page['account']['id'] !== $input['account']) {
            return $back->withErrors(['account' => 'Choose one of your saved accounts.']);
        }
        if ($page['requires_pin'] && trim((string) ($input['pin'] ?? '')) === '') {
            return $back->withErrors(['pin' => 'Enter your withdrawal PIN.']);
        }

        return $this->done($this->data->createWithdrawal($input), $back);
    }

    /* ------------------------------------------------------------------ history, information, support */

    public function history(Request $request, ?string $id = null): View
    {
        $type = (string) $request->query('type', '');
        $status = (string) $request->query('status', '');
        $date = static fn (mixed $v): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : '';

        $page = $this->data->history([
            'type' => in_array($type, ['deposit', 'withdraw'], true) ? $type : '',
            'status' => in_array($status, ['completed', 'pending', 'failed'], true) ? $status : '',
            'from' => $date($request->query('from')),
            'to' => $date($request->query('to')),
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 60),
        ], max(1, (int) $request->query('page', 1)));

        if ($id !== null) {
            $detail = $this->data->transaction($id);
            abort_if($detail === null, 404);
            $page['detail'] = $detail;
        }

        return view('player.funds.history', ['state' => $this->data->shell(), 'page' => $page]);
    }

    public function info(): View
    {
        return view('player.funds.info', ['state' => $this->data->shell(), 'page' => $this->data->info()]);
    }

    public function support(): View
    {
        return view('player.funds.support', ['state' => $this->data->shell(), 'page' => $this->data->support()]);
    }

    public function supportSend(Request $request): RedirectResponse
    {
        $page = $this->data->support();
        $input = $request->validate([
            'topic' => ['required', Rule::in($page['topics'])],
            'transaction' => ['nullable', 'string', 'max:64'],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:' . (FundsCenterData::SLIP_MAX_MB * 1024)],
        ]);
        $result = $this->data->sendSupportMessage($input, $request->file('attachment'));

        return redirect()->route('player.funds.support')
            ->with('fp_flash', ['type' => $result['ok'] ? 'ok' : 'err', 'text' => $result['message']]);
    }

    /* ------------------------------------------------------------------ helpers */

    /**
     * after a deposit / withdrawal was requested: its own page in History when the backend gave a reference, else the
     * list.  A refused request (ok = false) returns to the page the player came from, so it can be corrected.
     */
    private function done(array $result, ?RedirectResponse $back = null): RedirectResponse
    {
        $flash = ['type' => $result['ok'] ? 'ok' : 'err', 'text' => $result['message']];
        if (! $result['ok'] && $back !== null) {
            return $back->with('fp_flash', $flash);
        }
        $to = ! empty($result['id'])
            ? redirect()->route('player.funds.history.show', ['id' => $result['id']])
            : redirect()->route('player.funds.history');

        return $to->with('fp_flash', $flash);
    }

    /** a withdrawal page that has no method behind it: when none is open the methods page says so, otherwise it is a 404 */
    private function noWithdrawalPage(): RedirectResponse
    {
        abort_if($this->data->withdrawMethodKeys() !== [], 404);

        return redirect()->route('player.funds.withdraw.methods');
    }

    /** a plain method / account key from the query string, or null */
    private function key(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $value) === 1 ? $value : null;
    }

    /** a deposit reference (DP-20261124-ABCDEF123456) from the query string, or null */
    private function reference(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $value) === 1 ? $value : null;
    }

    /** a positive amount from the query string, or null */
    private function number(mixed $value): ?float
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $value = str_replace(',', '', (string) $value);

        return is_numeric($value) && (float) $value > 0 ? round((float) $value, 2) : null;
    }

    /** message when the amount is outside the limits of the method, else null */
    private function limitError(array $method, float $amount): ?string
    {
        $min = (float) $method['min'];
        $max = (float) $method['max'];

        return $amount < $min || $amount > $max
            ? $method['label'] . ' deposits must be between ' . $this->amountText($min) . ' and ' . $this->amountText($max) . '.'
            : null;
    }

    /** "฿1,000" for a whole amount, "฿12,450.75" for a fractional one (the same rule gold-center.js uses) */
    private function amountText(float $amount): string
    {
        return FundsView::money($amount, '฿', floor($amount) === $amount ? 0 : 2);
    }
}
