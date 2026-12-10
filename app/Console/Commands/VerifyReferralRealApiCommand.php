<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\CommissionStatus;
use App\Models\Agent;
use App\Models\AgentCommission;
use App\Models\Bet;
use App\Models\CommissionRule;
use App\Models\Draw;
use App\Models\ReferralLinkClick;
use App\Http\Controllers\Api\V1\ReferralCenterController;
use App\Models\User;
use App\Enums\WalletType;
use App\Services\Affiliate\AffiliateCommissionDisplayService;
use App\Services\Affiliate\ReferralCenterPageQuery;
use App\Services\Affiliate\ReferralCenterPageService;
use App\Services\Affiliate\ReferralCenterService;
use App\Services\Agent\AgentCommissionPayoutService;
use App\Services\Agent\PublicReferralLinkService;
use App\Services\Compliance\RealMoneyGate;
use App\Services\Finance\WalletHoldService;
use App\Services\Finance\WalletService;
use App\Services\Finance\WithdrawalRequestWithHoldService;
use App\Services\Withdrawal\WithdrawalKycGateService;
use App\Support\Config\StrictBoolean;
use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Read-only audit of the Referral & Affiliate Center's real-money chain in THIS application.
 *
 * It looks at the parts of the chain that live outside the Referral Center package and names every link that is
 * missing, wrong, closed on purpose, or cannot be proven from code:
 *
 *   member becomes an agent -> link & attribution -> commission accrues at bet placement -> the draw is settled and the
 *   hold passes -> agents:settle-commissions -> AgentCommissionPayoutService::settle credits the commission wallet
 *   -> Request Payout (withdrawal route, gates, KYC) -> approval -> bank rail
 *
 * It changes nothing: no money, no rows, no config. The one place that calls into code with side effects (the page
 * payload for --member, which may create an empty commission wallet exactly as opening the page would) runs inside a
 * transaction that is always rolled back. tests/Architecture/VerifyReferralRealApiCommandTest.php pins that.
 *
 * PASS = verified present and correct. FAIL = missing or wrong; the chain cannot work until fixed (exit code 1).
 * WARN = closed on purpose or an operator decision. INFO = a fact. A clean run proves the WIRING, not a payment:
 * push one staged withdrawal through before going live.
 */
final class VerifyReferralRealApiCommand extends Command
{
    private const PAYOUT_ROUTE = 'api.v1.me.referral-center.payout-requests.store';

    private const PAYOUT_URI = 'api/v1/me/referral-center/payout-requests';

    private const READ_API_URI = 'api/v1/me/referral-center';

    /** The member withdrawal endpoints of the app; the payout route is held to the protections of whichever of these exists. */
    private const WITHDRAWAL_REFERENCE_ROUTES = ['api.v1.withdrawals.store', 'api.v1.withdrawal.request', 'api.v1.wallet.withdraw'];

    /** @var list<string> */
    private const PAGE_ROUTES = [
        'player.referral', 'player.referral.link', 'player.referral.qr', 'player.referral.statistics',
        'player.referral.users', 'player.referral.commission', 'player.referral.earnings',
    ];

    /** Files that belong to the Referral Center package itself: they read the chain, they are not part of it. */
    private const PACKAGE_FILES = [
        'ReferralCenterService.php', 'ReferralCenterPageService.php', 'ReferralCenterPageController.php',
        'SettleAgentCommissionsCommand.php', 'VerifyReferralRealApiCommand.php', 'CommissionStatus.php',
    ];

    protected $signature = 'referral:verify-real-api
        {--member= : User id: also show what the pages and the Request Payout button would do for this member}
        {--json : Print the result as JSON}';

    protected $description = 'Read-only check of every link in the Referral Center real-money chain in this app; names what is missing';

    /** @var list<array{group: string, check: string, status: string, detail: string, fix: string}> */
    private array $results = [];

    public function handle(): int
    {
        $steps = [
            'Pages' => $this->pages(...),
            'Payout API' => $this->payoutApi(...),
            'Engine' => $this->engine(...),
            'Settlement' => $this->settlementContract(...),
            'Commission lifecycle' => $this->commissionLifecycle(...),
            'Switches' => $this->switches(...),
            'Schema' => $this->schema(...),
            'Bank rail' => $this->bankRail(...),
        ];

        $memberOption = $this->option('member');
        if ($memberOption !== null && $memberOption !== '') {
            $memberId = (int) $memberOption;
            $steps['Member'] = fn () => $this->member($memberId);
        }

        foreach ($steps as $group => $step) {
            try {
                $step();
            } catch (Throwable $e) {
                $this->add($group, 'check could not run', 'FAIL', $e::class.': '.$e->getMessage(), 'Fix that error, then run this command again.');
            }
        }

        return $this->report();
    }

    // ------------------------------------------------------------------ pages and read API

    private function pages(): void
    {
        $missing = array_values(array_filter(self::PAGE_ROUTES, static fn (string $name): bool => ! Route::has($name)));
        if ($missing !== []) {
            $this->add('Pages', 'seven page routes', 'FAIL', 'missing: '.implode(', ', $missing), 'Apply 01-connect-real-api/patches/referral-center-existing-files.patch (routes/web.php).');
        } else {
            $this->add('Pages', 'seven page routes', 'PASS', 'player.referral and its six sub-pages are registered.');
            $middleware = $this->middlewareOf(Route::getRoutes()->getByName('player.referral'));
            $this->add(
                'Pages',
                'pages require a signed-in member',
                $this->hasAuth($middleware) ? 'PASS' : 'FAIL',
                'middleware: '.($middleware === [] ? '(none)' : implode(', ', $middleware)),
                $this->hasAuth($middleware) ? '' : 'The controller reads $request->user(); put the referral route group behind auth.',
            );
            $guarded = in_array('active', $middleware, true) && $this->hasThrottle($middleware);
            $this->add(
                'Pages',
                'pages refuse suspended accounts and are rate limited',
                $guarded ? 'PASS' : 'WARN',
                'middleware: '.($middleware === [] ? '(none)' : implode(', ', $middleware)),
                $guarded ? '' : 'GET /'.self::READ_API_URI.' sits behind active and throttle:api; give the referral route group ->middleware([\'active\', \'throttle:api\']) as well.',
            );
        }

        $host = (string) config('referral_center.host_view', 'player.referral.host');
        $hostExists = view()->exists($host);
        $this->add(
            'Pages',
            'host view',
            $hostExists ? 'PASS' : 'FAIL',
            $host.($host === 'player.referral.host' ? ' (stand-alone page: no site header or sidebar)' : ''),
            $hostExists ? '' : 'Set REFERRAL_CENTER_HOST_VIEW to a view that exists.',
        );

        $read = $this->routeByUri(self::READ_API_URI, 'GET');
        $this->add(
            'Pages',
            'GET /'.self::READ_API_URI,
            $read instanceof RoutingRoute ? 'PASS' : 'FAIL',
            $read instanceof RoutingRoute ? 'registered as '.($read->getName() ?? '(unnamed)') : 'not registered',
            $read instanceof RoutingRoute ? '' : 'The pages share this endpoint\'s read model, so the API route is expected in routes/api.php.',
        );
    }

    // ------------------------------------------------------------------ the payout route behind Request Payout

    private function payoutApi(): void
    {
        $route = Route::getRoutes()->getByName(self::PAYOUT_ROUTE);
        if (! $route instanceof RoutingRoute) {
            $this->add(
                'Payout API',
                'route '.self::PAYOUT_ROUTE,
                'FAIL',
                'not registered, so the page gets no payout URL and Request Payout stays disabled',
                'Define POST /'.self::PAYOUT_URI.' with this exact name in routes/api.php (ReferralCenterController::requestPayout).',
            );

            return;
        }

        $this->add('Payout API', 'route '.self::PAYOUT_ROUTE, 'PASS', implode('|', $route->methods()).' /'.trim($route->uri(), '/'));

        $post = in_array('POST', $route->methods(), true);
        $this->add('Payout API', 'accepts POST', $post ? 'PASS' : 'FAIL', implode('|', $route->methods()), $post ? '' : 'The button POSTs; make the route a POST route.');

        $uri = trim($route->uri(), '/');
        $this->add(
            'Payout API',
            'URI is the documented one',
            $uri === self::PAYOUT_URI ? 'PASS' : 'WARN',
            '/'.$uri,
            $uri === self::PAYOUT_URI ? '' : 'The page builds its URL from the route, so it still works; docs and tests name /'.self::PAYOUT_URI.'.',
        );

        $middleware = $this->middlewareOf($route);
        $this->add('Payout API', 'middleware on the route', 'INFO', $middleware === [] ? '(none)' : implode(', ', $middleware));
        $this->add('Payout API', 'requires a signed-in member', $this->hasAuth($middleware) ? 'PASS' : 'FAIL', '', $this->hasAuth($middleware) ? '' : 'Put the route behind auth.');

        $reference = null;
        foreach (self::WITHDRAWAL_REFERENCE_ROUTES as $name) {
            $reference = Route::getRoutes()->getByName($name);
            if ($reference instanceof RoutingRoute) {
                break;
            }
        }
        if ($reference instanceof RoutingRoute) {
            $lacks = array_values(array_diff($this->middlewareOf($reference), $middleware));
            $this->add(
                'Payout API',
                'protections match the plain withdrawal route',
                $lacks === [] ? 'PASS' : 'WARN',
                $lacks === [] ? 'every middleware of '.$reference->getName().' is also here' : 'payout route lacks: '.implode(', ', $lacks),
                $lacks === [] ? '' : 'A payout request is a withdrawal request: give it the same throttle, age and legal-acceptance middleware.',
            );
        } else {
            $this->add('Payout API', 'protections match the plain withdrawal route', 'INFO', 'none of '.implode(', ', self::WITHDRAWAL_REFERENCE_ROUTES).' is registered, nothing to compare with');
        }

        // Referral payouts are Withdrawal rows made by the same WithdrawalService as member withdrawals, so the real-money
        // gate, KYC, responsible gaming, limits and wallet locks inside it apply to them unchanged.
        $service = $this->sourceOf(WithdrawalRequestWithHoldService::class) ?? '';
        $through = str_contains($service, 'WithdrawalService');
        $this->add(
            'Payout API',
            'the payout request runs through WithdrawalService (real-money gate, KYC, responsible gaming, limits)',
            $through ? 'PASS' : 'FAIL',
            $through ? 'WithdrawalRequestWithHoldService delegates to WithdrawalService' : 'WithdrawalRequestWithHoldService no longer delegates to WithdrawalService',
            $through ? '' : 'The referral payout would skip the gates inside WithdrawalService.',
        );

        $controller = $this->sourceOf(ReferralCenterController::class);
        $gated = $controller !== null && str_contains($controller, 'WithdrawalKycGateService') && str_contains($controller, 'requiresGate(');
        $this->add(
            'Payout API',
            'referral payouts pass the same KYC gate as member withdrawals',
            $gated ? 'PASS' : 'FAIL',
            $gated ? 'ReferralCenterController::requestPayout calls WithdrawalKycGateService' : 'ReferralCenterController does not call WithdrawalKycGateService: a payout above the KYC threshold would skip identity verification',
            $gated ? '' : 'Apply 01-connect-real-api/patches/referral-payout-kyc-gate.patch.',
        );
    }

    // ------------------------------------------------------------------ classes the pages and the button lean on

    private function engine(): void
    {
        $needs = [
            Agent::class => [], AgentCommission::class => [], Bet::class => [], ReferralLinkClick::class => [],
            CommissionRule::class => [], User::class => [],
            WalletService::class => ['getOrCreateWallet'],
            WalletHoldService::class => ['availableAmount'],
            RealMoneyGate::class => ['isOpen'],
            PublicReferralLinkService::class => ['publicUrlFor'],
            AgentCommissionPayoutService::class => ['settle'],
            Draw::class => [],
            WithdrawalKycGateService::class => ['requiresGate', 'gate'],
            AffiliateCommissionDisplayService::class => ['publicCatalogue'],
            ReferralCenterService::class => ['readModelFor', 'overviewFor', 'teamFor', 'agentFor', 'referredMembers', 'liveCommissions', 'earningsByDay', 'activeWindowDays'],
            StrictBoolean::class => [],
        ];

        $problems = [];
        foreach ($needs as $class => $methods) {
            if (! class_exists($class)) {
                $problems[] = $class.' does not exist';

                continue;
            }
            foreach ($methods as $method) {
                if (! method_exists($class, $method)) {
                    $problems[] = $class.'::'.$method.'() does not exist';
                }
            }
        }

        $this->add(
            'Engine',
            'classes and methods the pages and the button call',
            $problems === [] ? 'PASS' : 'FAIL',
            $problems === [] ? count($needs).' classes present with the expected methods' : implode('; ', $problems),
            $problems === [] ? '' : 'Missing ReferralCenterService methods mean 01-connect-real-api/patches/referral-center-existing-files.patch is not applied. A missing StrictBoolean breaks config/payment.php, real_money.php and glo.php at boot: add it or revert those configs.',
        );

        try {
            app(ReferralCenterPageService::class);
            $this->add('Engine', 'page service resolves from the container', 'PASS', 'every constructor dependency is bound');
        } catch (Throwable $e) {
            $this->add('Engine', 'page service resolves from the container', 'FAIL', $e->getMessage(), 'Bind or create the dependency named in the message.');
        }

        $registered = array_key_exists('agents:settle-commissions', Artisan::all());
        $this->add('Engine', 'artisan agents:settle-commissions registered', $registered ? 'PASS' : 'FAIL', '', $registered ? '' : 'Copy app/Console/Commands/SettleAgentCommissionsCommand.php (the version that calls AgentCommissionPayoutService::settle).');

    }

    // ------------------------------------------------------------------ the one assumed signature

    private function settlementContract(): void
    {
        if (! class_exists(AgentCommissionPayoutService::class) || ! method_exists(AgentCommissionPayoutService::class, 'settle')) {
            $this->add('Settlement', 'AgentCommissionPayoutService::settle()', 'FAIL', 'the commission writer or its settle() method does not exist', 'agents:settle-commissions calls it; without it nothing can be settled.');

            return;
        }

        $method = new ReflectionMethod(AgentCommissionPayoutService::class, 'settle');
        $names = array_map(static fn ($param): string => $param->getName(), $method->getParameters());
        $allOptional = array_filter($method->getParameters(), static fn ($param): bool => ! $param->isOptional()) === [];
        $ok = $method->isPublic() && ! $method->isStatic() && array_slice($names, 0, 3) === ['drawId', 'agentId', 'reviewerId'] && $allOptional;
        $this->add(
            'Settlement',
            'settle(drawId, agentId, reviewerId) signature',
            $ok ? 'PASS' : 'FAIL',
            'settle('.implode(', ', $names).')',
            $ok ? '' : 'agents:settle-commissions calls settle(drawId: ..., reviewerId: ...) with named arguments; adjust that one call.',
        );

        $routes = method_exists(AgentCommissionPayoutService::class, 'targetWalletType');
        $this->add(
            'Settlement',
            'the writer credits the configured wallet type',
            $routes ? 'PASS' : 'FAIL',
            $routes
                ? 'targetWalletType() exists; agent.settlement.target_wallet_type = '.var_export(config('agent.settlement.target_wallet_type'), true)
                : 'no targetWalletType(): the writer credits the user\'s lowest-id wallet (usually the cash wallet) while the Referral Center and Request Payout use the commission wallet, so a settled commission would never appear as available',
            $routes ? '' : 'Apply 02-missing-backend/patches/agent-commission-payout-commission-wallet.patch.',
        );

        $type = WalletType::tryFrom((string) config('agent.settlement.target_wallet_type', WalletType::Commission->value));
        $this->add(
            'Settlement',
            'agent.settlement.target_wallet_type is a withdrawable wallet type',
            $type instanceof WalletType && $type->canWithdraw() ? 'PASS' : 'FAIL',
            var_export(config('agent.settlement.target_wallet_type'), true),
            $type instanceof WalletType && $type->canWithdraw() ? '' : 'Use commission (the value documented in config/agent.php).',
        );
    }

    // ------------------------------------------------------------------ accrue -> Payable -> settle

    private function commissionLifecycle(): void
    {
        $needed = ['Accrued', 'Paid', 'Cancelled', 'Reversed'];
        $cases = array_map(static fn ($case): string => $case->getName(), (new ReflectionEnum(CommissionStatus::class))->getCases());
        $absent = array_values(array_diff($needed, $cases));
        $this->add(
            'Commission lifecycle',
            'CommissionStatus cases the pages and the settlement read',
            $absent === [] ? 'PASS' : 'FAIL',
            $absent === [] ? implode(', ', $cases) : 'missing: '.implode(', ', $absent),
            $absent === [] ? '' : 'The page service and the settlement command use these cases.',
        );

        $accrue = $this->scan('/AgentCommission::(?:query\(\)->)?(?:create|insert|firstOrCreate|updateOrCreate)\b|new\s+AgentCommission\b/');
        $this->add(
            'Commission lifecycle',
            'something creates agent_commissions rows (accrual)',
            $accrue !== [] ? 'PASS' : 'FAIL',
            $accrue !== [] ? $this->sample($accrue) : 'no code outside the Referral Center package creates commission rows',
            $accrue !== [] ? 'Confirm it runs when a bet is placed, not only in tests.' : 'Commissions never accrue, so the pages stay at zero. This is the first link of the chain.',
        );

        if ($this->scan('/\bclass\s+AgentCommissionAccrualService\b/') !== []) {
            $callers = $this->scan('/\bAgentCommissionAccrualService\b|accrueForBet\(/', ['AgentCommissionAccrualService.php']);
            $this->add(
                'Commission lifecycle',
                'something calls the accrual service when a bet is placed',
                $callers !== [] ? 'PASS' : 'WARN',
                $callers !== [] ? $this->sample($callers) : 'no caller found outside the service itself',
                $callers !== [] ? '' : 'It may be resolved through an interface or the container: confirm a bet purchase actually reaches it.',
            );
        }

        $attribute = $this->scan('/referred_by_agent_id/');
        $this->add(
            'Commission lifecycle',
            'something attributes a new member to an agent',
            $attribute !== [] ? 'PASS' : 'FAIL',
            $attribute !== [] ? $this->sample($attribute) : 'no code writes preferences.referred_by_agent_id',
            $attribute !== [] ? '' : 'Nobody lands in the referral team, so no bet earns a commission.',
        );

        $command = array_key_exists('agents:settle-commissions', Artisan::all());
        $others = $this->scan('/->(?:settle|settleForDraw|settleForAgent)\(/', ['AgentCommissionPayoutService.php', 'AgentSettlementService.php', 'AgentCommissionSettlementService.php', 'AgentCommissionService.php'], '/\b(?:AgentCommissionPayoutService|AgentSettlementService|AgentCommissionSettlementService|AgentCommissionService)\b/');
        $this->add(
            'Commission lifecycle',
            'something settles commissions into wallets (calls the payout writer)',
            $command || $others !== [] ? 'PASS' : 'FAIL',
            trim(($command ? 'agents:settle-commissions (this package). ' : '').($others !== [] ? 'Other callers: '.$this->sample($others) : '')) ?: 'nothing calls AgentCommissionPayoutService::settle()',
            $command || $others !== [] ? 'Nothing runs it by itself: an operator runs it (see the scheduling line).' : 'Without a caller an accrued commission is never paid. Copy app/Console/Commands/SettleAgentCommissionsCommand.php.',
        );

        $payable = $this->scan('/CommissionStatus::Payable\b/');
        $this->add(
            'Commission lifecycle',
            'CommissionStatus::Payable',
            'INFO',
            $payable === []
                ? 'never referenced: settlement does not need it, the writer pays every unpaid, uncancelled commission of the draw'
                : 'referenced in: '.$this->sample($payable).' (settlement does not need it: the writer pays every unpaid, uncancelled commission of the draw)',
        );

        $scheduled = $this->scanFiles(['routes/console.php', 'bootstrap/app.php', 'app/Console/Kernel.php'], '/commission/i');
        $this->add(
            'Commission lifecycle',
            'scheduled commission jobs',
            'INFO',
            $scheduled !== [] ? $this->sample($scheduled) : 'none found (settlement is an operator action by design)',
        );
    }

    // ------------------------------------------------------------------ switches: closed on purpose are WARN, not FAIL

    private function switches(): void
    {
        $gateOpen = null;
        if (class_exists(RealMoneyGate::class) && method_exists(RealMoneyGate::class, 'isOpen')) {
            $gateOpen = (bool) app(RealMoneyGate::class)->isOpen();
        }
        $this->switchRow('real-money gate (RealMoneyGate::isOpen)', $gateOpen, 'Needs REAL_MONEY_ENABLED=true, a complete licence and a passing money:technical-readiness (see INSTALL.md).');
        $this->switchRow('payment.withdrawal.enabled', (bool) config('payment.withdrawal.enabled', false), 'Set the payment withdrawal switch on; the Request Payout button follows it.');
        $this->switchRow('agent.settlement.enabled', config('agent.settlement.enabled') === true, 'Hard-coded false in config/agent.php on purpose: open it only by a reviewed code change, after a staged settlement worked.');

        $this->add('Switches', 'agent.enabled / agent.commission_enabled', 'INFO', var_export(config('agent.enabled'), true).' / '.var_export(config('agent.commission_enabled'), true).' (no code in this app reads them: accrual depends on the agent being Active)');
        $this->add('Switches', 'agent.settlement.require_manual_approval / batch_size', 'INFO', var_export(config('agent.settlement.require_manual_approval'), true).' / '.var_export(config('agent.settlement.batch_size'), true).' (the command needs --reviewer; batch_size is draws per run)');
        $this->add('Switches', 'agent.pending.hold_hours_before_payable', 'INFO', var_export(config('agent.pending.hold_hours_before_payable'), true).' hours after draws.completed_at (enforced by agents:settle-commissions)');
        $this->add('Switches', 'agent.commission.min_payable_amount', 'INFO', var_export(config('agent.commission.min_payable_amount'), true).' (not applied: the engine has no per-agent minimum)');
        $this->add('Switches', 'rewards.referral.active_window_days', 'INFO', var_export(config('rewards.referral.active_window_days', 30), true));

        foreach (['min', 'max'] as $bound) {
            $finance = config('finance.withdrawal.'.$bound);
            $payment = config('payment.withdrawal.'.$bound);
            $label = 'withdrawal '.$bound.': finance.* vs payment.*';
            if (! is_numeric($finance) || ! is_numeric($payment)) {
                $this->add('Switches', $label, 'INFO', 'finance='.var_export($finance, true).' payment='.var_export($payment, true).' (one of them is not set)');

                continue;
            }

            $differs = bccomp(bcadd((string) $finance, '0', 2), bcadd((string) $payment, '0', 2), 2) !== 0;
            $this->add(
                'Switches',
                $label,
                $differs ? 'WARN' : 'PASS',
                ($differs ? 'DIFFER ' : 'same ').'finance='.$finance.' payment='.$payment,
                $differs ? 'The engine applies finance.*; the web withdrawal page shows payment.*. Set FINANCE_'.strtoupper($bound).'_WITHDRAWAL in production so both read the same value.' : '',
            );
        }
    }

    private function switchRow(string $name, ?bool $open, string $howToOpen): void
    {
        if ($open === null) {
            $this->add('Switches', $name, 'WARN', 'cannot be evaluated (class or method missing)', $howToOpen);

            return;
        }

        $this->add('Switches', $name, $open ? 'PASS' : 'WARN', $open ? 'open' : 'closed (the shipped default: no money moves)', $open ? '' : $howToOpen);
    }

    // ------------------------------------------------------------------ the tables and columns the pages read

    private function schema(): void
    {
        $needs = [
            Agent::class => ['id', 'user_id', 'agent_code', 'commission_rate', 'total_referrals', 'total_commission_earned', 'total_commission_paid'],
            AgentCommission::class => ['id', 'agent_id', 'bet_id', 'user_id', 'draw_id', 'status', 'currency', 'commission_amount', 'accrued_at', 'created_at'],
            Bet::class => ['id', 'user_id', 'created_at'],
            ReferralLinkClick::class => ['agent_id'],
            CommissionRule::class => ['is_active', 'tier_level'],
            Draw::class => ['id', 'status', 'completed_at'],
            User::class => ['id', 'username', 'name', 'preferences', 'created_at'],
        ];

        $problems = [];
        foreach ($needs as $model => $columns) {
            $table = (new $model())->getTable();
            if (! Schema::hasTable($table)) {
                $problems[] = $table.' (table)';

                continue;
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    $problems[] = $table.'.'.$column;
                }
            }
        }

        $this->add(
            'Schema',
            'tables and columns the pages read',
            $problems === [] ? 'PASS' : 'FAIL',
            $problems === [] ? count($needs).' tables, every column present' : 'missing: '.implode(', ', $problems),
            $problems === [] ? '' : 'Add a migration, or tell me the real column names and I will point the read model at them.',
        );
    }

    // ------------------------------------------------------------------ outbound rail

    private function bankRail(): void
    {
        $enabled = (bool) config('thai_payout.enabled', false);
        $this->add(
            'Bank rail',
            'thai_payout.enabled',
            $enabled ? 'PASS' : 'WARN',
            $enabled ? 'on, default bank: '.var_export(config('thai_payout.default_bank'), true) : 'off: an approved withdrawal cannot be paid out automatically',
            $enabled ? '' : 'See "real money" in INSTALL.md for the THAI_PAYOUT_* keys of the rail you will use.',
        );

        $readiness = array_key_exists('money:technical-readiness', Artisan::all());
        $this->add(
            'Bank rail',
            'money:technical-readiness command',
            $readiness ? 'INFO' : 'WARN',
            $readiness ? 'exists: run it before opening the gate (REAL_MONEY_REQUIRE_READINESS_PASS defaults to true)' : 'not found',
        );

        $this->add(
            'Bank rail',
            'payout destination',
            'INFO',
            'The page sends amount and idempotency_key (and optionally member_bank_account_id); ReferralPayoutRequestService resolves the destination through MemberBankAccountService::resolveForWithdrawal, the member\'s verified bank account. Only a staged withdrawal proves the rail itself.',
        );
    }

    // ------------------------------------------------------------------ one member: what the pages and the button would do

    private function member(int $id): void
    {
        $user = User::query()->find($id);
        if (! $user instanceof User) {
            $this->add('Member', 'user #'.$id, 'FAIL', 'not found', 'Pass an existing user id.');

            return;
        }

        $this->add('Member', 'user', 'INFO', '#'.$id.' '.(string) ($user->username ?: $user->name));

        $center = app(ReferralCenterService::class);
        $agent = $center->agentFor($user);
        if (! $agent instanceof Agent) {
            $this->add('Member', 'agent profile', 'WARN', 'none: the pages show the empty state (no link, zero figures, payout disabled)', 'An Agent row for this member, created and approved by an admin with a commission_rate above 0, is what makes the member earn.');
        } else {
            $rate = (string) $agent->commission_rate;
            $max = config('agent.commission.max_rate');
            $rateOk = is_numeric($rate) && bccomp($rate, '0', 4) > 0 && (! is_numeric($max) || bccomp($rate, (string) $max, 4) <= 0);
            $this->add(
                'Member',
                'agent profile',
                $rateOk ? 'PASS' : 'WARN',
                'agent #'.$agent->getKey().' code '.(string) $agent->agent_code.' rate '.$rate.' (a fraction: 0.0500 = 5%) status '.var_export($agent->getAttribute('status'), true),
                $rateOk ? '' : 'Commission is 0 until an admin sets a rate above 0 (and not above agent.commission.max_rate) and activates the agent.',
            );

            $rows = AgentCommission::query()
                ->where('agent_id', $agent->getKey())
                ->selectRaw('status, COUNT(*) as row_count, COALESCE(SUM(commission_amount), 0) as row_total')
                ->groupBy('status')
                ->get();
            $summary = [];
            foreach ($rows as $row) {
                $summary[] = (string) $row->status.': '.(int) $row->row_count.' row(s), '.$this->money($row->row_total);
            }
            $this->add('Member', 'commission rows by status', 'INFO', $summary === [] ? 'none yet' : implode('; ', $summary));
        }

        // Opening the page may create an empty commission wallet. Nothing may persist from this command.
        DB::beginTransaction();
        try {
            $payload = app(ReferralCenterPageService::class)->payload(
                $user,
                ReferralCenterPageQuery::fromRequest(Request::create('/referral', 'GET')),
                ['link', 'stats', 'commission'],
            );
        } finally {
            DB::rollBack();
        }

        $this->add('Member', 'referral link on the page', 'INFO', (string) (data_get($payload, 'link.url') ?: '(none)'));
        $this->add(
            'Member',
            'figures on the page',
            'INFO',
            'referrals '.(string) data_get($payload, 'stats.total', '0').', active '.(string) data_get($payload, 'stats.active', '0')
            .', lifetime '.$this->money(data_get($payload, 'commission.total')).', pending '.$this->money(data_get($payload, 'commission.pending'))
            .', available '.$this->money(data_get($payload, 'commission.available')),
        );

        $available = $this->money(data_get($payload, 'commission.available'));
        $minimum = $this->money(data_get($payload, 'program.min_payout'));
        $why = [];
        if (! $agent instanceof Agent) {
            $why[] = 'the member has no agent profile';
        }
        if (! (bool) config('payment.withdrawal.enabled', false)) {
            $why[] = 'payment.withdrawal.enabled is false';
        }
        if (class_exists(RealMoneyGate::class) && ! app(RealMoneyGate::class)->isOpen()) {
            $why[] = 'the real-money gate is closed';
        }
        if (bccomp($available, '0.00', 2) <= 0) {
            $why[] = 'available commission balance is 0.00 (nothing has been settled into the commission wallet)';
        } elseif (bccomp($available, $minimum, 2) < 0) {
            $why[] = 'available '.$available.' is below the withdrawal minimum '.$minimum;
        }
        if (data_get($payload, 'api.payout') === null) {
            $why[] = 'the payout route is not registered';
        }

        $enabled = (bool) data_get($payload, 'commission.can_request_payout', false) && $why === [];
        $this->add(
            'Member',
            'Request Payout button',
            $enabled ? 'PASS' : 'WARN',
            $enabled ? 'enabled for '.$available.' (KYC, responsible gaming, bank account and limits are still applied by the withdrawal flow when pressed)' : 'disabled: '.implode('; ', $why),
        );
    }

    // ------------------------------------------------------------------ helpers

    private function add(string $group, string $check, string $status, string $detail, string $fix = ''): void
    {
        $this->results[] = ['group' => $group, 'check' => $check, 'status' => $status, 'detail' => $detail, 'fix' => $fix];
    }

    private function report(): int
    {
        $counts = ['PASS' => 0, 'WARN' => 0, 'FAIL' => 0, 'INFO' => 0];
        foreach ($this->results as $row) {
            $counts[$row['status']]++;
        }

        $note = 'A clean run proves the wiring, not a payment: push one staged withdrawal end to end before going live.';

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode(
                ['summary' => $counts, 'note' => $note, 'checks' => $this->results],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));

            return $counts['FAIL'] > 0 ? self::FAILURE : self::SUCCESS;
        }

        $this->line('Referral Center real-API chain');
        $group = '';
        foreach ($this->results as $row) {
            if ($row['group'] !== $group) {
                $group = $row['group'];
                $this->newLine();
                $this->line('<options=bold>'.OutputFormatter::escape($group).'</>');
            }

            $color = ['PASS' => 'green', 'WARN' => 'yellow', 'FAIL' => 'red', 'INFO' => 'gray'][$row['status']];
            $this->line('  <fg='.$color.'>'.$row['status'].'</>  '.OutputFormatter::escape($row['check'].($row['detail'] !== '' ? ': '.$row['detail'] : '')));
            if ($row['fix'] !== '' && in_array($row['status'], ['FAIL', 'WARN'], true)) {
                $this->line('        -> '.OutputFormatter::escape($row['fix']));
            }
        }

        $this->newLine();
        $this->line(sprintf('%d PASS, %d WARN, %d FAIL, %d INFO', $counts['PASS'], $counts['WARN'], $counts['FAIL'], $counts['INFO']));
        if ($counts['FAIL'] > 0) {
            $this->error('NOT COMPLETE: '.$counts['FAIL'].' link(s) of the chain are missing or wrong. Fix the FAIL lines above.');
        } elseif ($counts['WARN'] > 0) {
            $this->warn('Wiring is present. '.$counts['WARN'].' switch(es) or decision(s) are still open: see the WARN lines.');
        } else {
            $this->info('Every check passed.');
        }
        $this->line($note);

        return $counts['FAIL'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function sourceOf(string $class): ?string
    {
        if (! class_exists($class)) {
            return null;
        }

        $file = (new ReflectionClass($class))->getFileName();
        $lines = is_string($file) && is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : false;

        return $lines === false ? null : implode("\n", $lines);
    }

    /** @return list<string> */
    private function middlewareOf(?RoutingRoute $route): array
    {
        if (! $route instanceof RoutingRoute) {
            return [];
        }

        return array_values(array_filter($route->gatherMiddleware(), 'is_string'));
    }

    /** @param list<string> $middleware */
    private function hasAuth(array $middleware): bool
    {
        foreach ($middleware as $name) {
            if (str_starts_with($name, 'auth') || str_contains($name, 'Authenticate')) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $middleware */
    private function hasThrottle(array $middleware): bool
    {
        foreach ($middleware as $name) {
            if (str_starts_with($name, 'throttle')) {
                return true;
            }
        }

        return false;
    }

    private function routeByUri(string $uri, string $method): ?RoutingRoute
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (trim($route->uri(), '/') === $uri && in_array($method, $route->methods(), true)) {
                return $route;
            }
        }

        return null;
    }

    private function money(mixed $value): string
    {
        return is_numeric($value) ? bcadd((string) $value, '0', 2) : '0.00';
    }

    /** @param list<string> $hits */
    private function sample(array $hits): string
    {
        $shown = array_slice($hits, 0, 6);
        $more = count($hits) - count($shown);

        return implode(' | ', $shown).($more > 0 ? ' | +'.$more.' more' : '');
    }

    /**
     * Lines of app/, routes/ and bootstrap/ that match, as `relative/path.php:LINE: code`. The Referral Center's own
     * files are skipped: they read the chain, they are not part of it.
     *
     * @param list<string> $skip more file names to leave out
     * @param string|null $fileGate only files whose whole text matches this pattern are searched
     * @return list<string>
     */
    private function scan(string $pattern, array $skip = [], ?string $fileGate = null): array
    {
        $hits = [];
        foreach ([app_path(), base_path('routes'), base_path('bootstrap')] as $dir) {
            if (! is_dir($dir)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php' || in_array($file->getFilename(), array_merge(self::PACKAGE_FILES, $skip), true)) {
                    continue;
                }

                $hits = array_merge($hits, $this->matches($file->getPathname(), $pattern, $fileGate));
            }
        }

        return $hits;
    }

    /**
     * @param list<string> $relativePaths
     * @return list<string>
     */
    private function scanFiles(array $relativePaths, string $pattern): array
    {
        $hits = [];
        foreach ($relativePaths as $relative) {
            $path = base_path($relative);
            if (is_file($path)) {
                $hits = array_merge($hits, $this->matches($path, $pattern));
            }
        }

        return $hits;
    }

    /** @return list<string> */
    private function matches(string $path, string $pattern, ?string $fileGate = null): array
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false || ($fileGate !== null && preg_match($fileGate, implode("\n", $lines)) !== 1)) {
            return [];
        }

        $relative = ltrim(str_replace([base_path(), '\\'], ['', '/'], $path), '/');
        $hits = [];
        foreach ($lines as $number => $line) {
            if (preg_match($pattern, $line) === 1) {
                $code = trim($line);
                $hits[] = $relative.':'.($number + 1).': '.(strlen($code) > 120 ? substr($code, 0, 117).'...' : $code);
            }
        }

        return $hits;
    }
}
