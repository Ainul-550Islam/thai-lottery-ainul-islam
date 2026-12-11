<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\LegalDocumentAdminController;
use App\Http\Controllers\Admin\LottoFinExecutiveDashboardController;
use App\Http\Controllers\Api\V1\AccountGradeApiController;
use App\Http\Controllers\Api\V1\Admin\OperationsController;
use App\Http\Controllers\Api\V1\Admin\Security\BlockedIpController;
use App\Http\Controllers\Api\V1\Admin\Security\FraudAlertController;
use App\Http\Controllers\Api\V1\Admin\Security\MalwareReviewController;
use App\Http\Controllers\Api\V1\Admin\Security\SecurityOverviewController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BankAccountController;
use App\Http\Controllers\Api\V1\CashbackController;
use App\Http\Controllers\Api\V1\DashboardSummaryController;
use App\Http\Controllers\Api\V1\LoginHistoryController;
use App\Http\Controllers\Api\V1\ReferralCenterController;
use App\Http\Controllers\Api\V1\RewardController;
use App\Http\Controllers\Api\V1\AccountGradeHistoryController;
use App\Http\Controllers\Api\V1\BettingAnalyticsController;
use App\Http\Controllers\Api\V1\CouponController;
use App\Http\Controllers\Api\V1\PushTokenController;
use App\Http\Controllers\Api\V1\SupportCaseController;
use App\Http\Controllers\Api\V1\TestimonialController;
use App\Http\Controllers\Api\V1\WalletTransactionController;
use App\Http\Controllers\Api\V1\BetAmendmentController;
use App\Http\Controllers\Api\V1\BetCancellationController;
use App\Http\Controllers\Api\V1\BetController;
use App\Http\Controllers\Api\V1\BetPurchaseController;
use App\Http\Controllers\Api\V1\BetSlipController;
use App\Http\Controllers\Api\V1\MyBetsController;
use App\Http\Controllers\Api\V1\WalletOverviewController;
use App\Http\Controllers\Api\V1\ProfileOverviewController;
use App\Http\Controllers\Api\V1\PlayerSecurityOverviewController;
use App\Http\Controllers\Api\V1\NotificationPreferenceController;
use App\Http\Controllers\Api\V1\ActivePromotionsController;
use App\Http\Controllers\Api\V1\ComplianceController;
use App\Http\Controllers\Api\V1\SupportConversationController;
use App\Http\Controllers\Api\V1\PlayerHealthController;
use App\Http\Controllers\Api\V1\BingoLotteryController;
use App\Http\Controllers\Api\V1\BulkBetController;
use App\Http\Controllers\Api\V1\DepositController;
use App\Http\Controllers\Api\V1\DrawController;
use App\Http\Controllers\Api\V1\DrawResultController;
use App\Http\Controllers\Api\V1\GloController;
use App\Http\Controllers\Api\V1\HomeController;
use App\Http\Controllers\Api\V1\KycController;
use App\Http\Controllers\Api\V1\NationalLotteryController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PaymentWebhookController;
use App\Http\Controllers\Api\V1\PayoutController;
use App\Http\Controllers\Api\V1\PcsoLotteryController;
use App\Http\Controllers\Api\V1\PrizeClaimController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\ResponsibleGamingController;
use App\Http\Controllers\Api\V1\SecurityController;
use App\Http\Controllers\Api\V1\TicketController;
use App\Http\Controllers\Api\V1\TicketOwnershipController;
use App\Http\Controllers\Api\V1\TicketProductController;
use App\Http\Controllers\Api\V1\TicketVerificationController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\Api\V1\WalletConversionController;
use App\Http\Controllers\Api\V1\ExchangeRateController;
use App\Http\Controllers\Api\V1\WeeklyLotteryController;
use App\Http\Controllers\Api\V1\WithdrawalController;
use App\Http\Controllers\Auth\TotpMfaController;
use App\Http\Controllers\Betting\ThaiLotteryBettingController;
use App\Http\Controllers\GloResultsPageController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Legal\AccountAgeVerificationController;
use App\Http\Controllers\Legal\LegalConsentController;
use App\Http\Controllers\LottoDiscountController;
use App\Http\Controllers\Payment\DepositMethodsPageController;
use App\Http\Controllers\Payment\WithdrawalMethodsPageController;
use App\Http\Controllers\Player\LotteryHistoryPortalController;
use App\Http\Controllers\Player\PlayerDashboardController;
use App\Http\Controllers\Player\PlayerProfilePortalController;
use App\Http\Controllers\Player\PlayerSecuritySettingsController;
use App\Http\Controllers\Player\PlayerSettingsPortalController;
use App\Http\Controllers\Api\V1\GloL6PurchaseController;
use App\Http\Controllers\Api\V1\PlayerTicketCenterController;
use App\Http\Controllers\PrizeVerificationController;
use App\Http\Controllers\PublicContactController;
use App\Http\Controllers\PublicDownloadAppController;
use App\Http\Controllers\PublicFaqController;
use App\Http\Controllers\PublicGradeController;
use App\Http\Controllers\PublicHowToPlayController;
use App\Http\Controllers\PublicLegalFeesController;
use App\Http\Controllers\PublicLegalPrivacyController;
use App\Http\Controllers\PublicLegalTermsController;
use App\Http\Controllers\PublicLottoDiscountController;
use App\Http\Controllers\PublicPrizeVerificationController;
use App\Http\Controllers\PublicServicePagesController;
use App\Http\Controllers\PublicVerificationController;
use App\Support\Admin\AdminAccess;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Phase 4.4 establishes the project's first HTTP surface. Phase 1 left this
| file as a placeholder, so there was no existing route convention to
| preserve and this file defines it: everything lives under an explicit
| /api/v1 prefix with named routes, so a future v2 can be added beside it
| without renaming or breaking v1.
|
| WHY EVERY ROUTE IS AUTHENTICATED
| There is no public endpoint here. Not a price list, not a draw list, not a
| market list. Every route in this file sits behind auth:sanctum, so an
| unauthenticated request cannot reach a controller at all - it is stopped by
| middleware before any application code runs.
|
| THE MIDDLEWARE STACK, AND WHY EACH LAYER IS PRESENT
| - auth:sanctum: establishes WHO the caller is. Sanctum is already installed,
|   the personal_access_tokens migration already exists, and App\Models\User
|   already uses HasApiTokens - so this is the project's existing mechanism,
|   not a new one.
| - active: the existing EnsureUserIsActive middleware. Authentication proves
|   identity; it does not prove the account is permitted to trade. A suspended
|   player holding a still-valid token is stopped here.
| - throttle:api: a per-caller ceiling on the whole surface.
| - throttle:bet: an additional, much tighter ceiling on the purchase route
|   only. Both limiters are configured from config/security.php, which already
|   declared these values and noted that "Named limiters are registered from
|   these values in a later phase" - Phase 4.4 is that phase, and they are
|   registered in AppServiceProvider.
|
| WHAT IS DELIBERATELY NOT HERE
| No payment gateway route, no webhook route, no draw-result or settlement
| route, no payout route, no agent route, no admin route. Those belong to
| later phases and adding an empty stub for them now would imply a contract
| this phase cannot honour.
|
| The `wallet.active` middleware is also deliberately not applied to the
| purchase route. Wallet state is checked inside the Phase 4.3 purchase, under
| the wallet's own row lock, and that is the check that actually decides the
| outcome. A second check out here would be a weaker duplicate of a financial
| rule this phase must not duplicate.
|
*/

/*
|--------------------------------------------------------------------------
| Public Health & Observability Probes
|--------------------------------------------------------------------------
*/
Route::get('/health', [HealthController::class, 'health'])->name('api.health');
Route::get('/ready', [HealthController::class, 'ready'])->name('api.ready');
Route::get('/live', [HealthController::class, 'live'])->name('api.live');
Route::get('/v1/health', [HealthController::class, 'health'])->name('api.v1.health');
Route::get('/v1/ready', [HealthController::class, 'ready'])->name('api.v1.ready');
Route::get('/v1/live', [HealthController::class, 'live'])->name('api.v1.live');

/*
|--------------------------------------------------------------------------
| Batch 3: load-balancer probes — REGISTERED IN routes/web.php, NOT HERE
|--------------------------------------------------------------------------
|
| The Batch 3 contract is a BARE path: GET /health/live and GET /health/ready.
| Anything in this file inherits the `api` prefix from withRouting(api: ...), so
| the same routes declared here would answer at /api/health/live instead — a
| silently wrong URL that a load balancer configured from the spec would never
| call.
|
| They cannot live in routes/web.php under their natural names either:
| /up/live and /up/ready already register `health.live` and `health.ready`, and
| Laravel overwrites a duplicate route name rather than complaining, which means
| url()->route('health.live') would start resolving to the new probes and quietly
| redirect existing monitoring to a different contract.
|
| So: bare paths in web.php, names `probe.live` and `probe.ready`, and this
| comment stays here as the signpost for the next reader looking for them.
| Asserted by PlayerRoutesTest::test_the_health_liveness_probe_is_public.
|

/*
|--------------------------------------------------------------------------
| Batch 3: public compliance statements (no auth)
|--------------------------------------------------------------------------
|
| Returns only attestation-backed badges plus the two policy notices. With no
| attestation rows seeded the `badges` array is empty, which is the honest answer
| and the reason no licence text is hardcoded in a view.
|
*/
Route::get('/v1/public/compliance-badges', [ComplianceController::class, 'badges'])
    ->middleware('throttle:api')
    ->name('api.v1.public.compliance-badges');

/*
|--------------------------------------------------------------------------
| Authentication (added after Phase 5.1)
|--------------------------------------------------------------------------
|
| Phase 4.4 stated that every route on this surface is authenticated, and it was
| right to - but it left no route that could ISSUE a credential, so no client
| could reach any endpoint at all. The token surface below is the minimum that
| makes the existing surface usable, built on the Sanctum installation the
| project already had.
|
| /auth/login is the ONE public route in this file. It carries `throttle:login`,
| a limiter registered in AppServiceProvider from the login ceilings that
| config/security.php already declared and keyed, per that config, on the
| submitted identifier AND the client IP - so neither an account nor an address
| can be attacked freely. It does NOT carry `active`: that middleware requires an
| authenticated user, and account status is checked inside the controller.
|
*/
Route::prefix('v1/auth')
    ->name('api.v1.auth.')
    ->group(function (): void {
        Route::post('/login', [AuthController::class, 'login'])
            ->middleware('throttle:login')
            ->name('login');

        Route::middleware(['auth:sanctum', 'throttle:api'])->group(function (): void {
            // `active` is applied to /me and /logout but NOT relaxed anywhere: a suspended
            // account may still revoke its own token, which is why logout is grouped here
            // with the same middleware the rest of the surface uses.
            Route::get('/me', [AuthController::class, 'me'])->middleware('active')->name('me');
            Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

        });
    });

/*
|--------------------------------------------------------------------------
| Legal acknowledgement and age-attestation APIs
|--------------------------------------------------------------------------
*/
Route::prefix('v1/legal')
    ->name('api.v1.legal.')
    ->middleware(['auth:sanctum', 'throttle:api', 'active'])
    ->group(function (): void {
        Route::get('/documents/current', [LegalConsentController::class, 'currentApi'])->name('documents.current');
        Route::get('/consents', [LegalConsentController::class, 'historyApi'])->name('consents.history');
        Route::post('/consents', [LegalConsentController::class, 'storeApi'])
            ->middleware('throttle:account-verification')
            ->name('consents.store');
        Route::get('/age-attestation', [AccountAgeVerificationController::class, 'statusApi'])->name('age-attestation.status');
        Route::post('/age-attestation', [AccountAgeVerificationController::class, 'storeApi'])
            ->middleware('throttle:account-verification')
            ->name('age-attestation.store');
    });

Route::prefix('v1/admin/legal-documents')
    ->name('api.v1.admin.legal-documents.')
    ->middleware(['auth:sanctum', 'throttle:api', 'active', 'can:manage-legal-documents'])
    ->group(function (): void {
        Route::get('/', [LegalDocumentAdminController::class, 'index'])->name('index');
        Route::get('/template/{type}/{locale}', [LegalDocumentAdminController::class, 'template'])
            ->where(['type' => 'terms|privacy', 'locale' => 'en|th'])
            ->name('template');
        Route::post('/', [LegalDocumentAdminController::class, 'store'])->name('store');
        Route::get('/{document}', [LegalDocumentAdminController::class, 'show'])
            ->whereNumber('document')
            ->name('show');
        Route::put('/{document}', [LegalDocumentAdminController::class, 'update'])
            ->whereNumber('document')
            ->name('update');
        Route::patch('/{document}', [LegalDocumentAdminController::class, 'update'])
            ->whereNumber('document')
            ->name('patch');
        Route::post('/{document}/publish', [LegalDocumentAdminController::class, 'publish'])
            ->whereNumber('document')
            ->name('publish');
    });

/*
|--------------------------------------------------------------------------
| Account grade (parity batch)
|--------------------------------------------------------------------------
|
| The caller's OWN grade, spend window, next tier and per-game
| entitlements. The subject is ALWAYS $request->user(): no user id is
| accepted from the request, so cross-user access (IDOR) has no route
| in, and any submitted grade / discount / spend / rule_version fields
| are ignored wholesale — the request body is never read at all.
|
*/
Route::prefix('v1/account')
    ->name('api.v1.account.')
    ->middleware(['auth:sanctum', 'throttle:api', 'active'])
    ->group(function (): void {
        Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
        Route::get('/grade', [AccountGradeApiController::class, 'show'])->name('grade.show');
        Route::get('/grade/entitlements', [AccountGradeApiController::class, 'entitlements'])->name('grade.entitlements');
    });

Route::middleware(['throttle:glo.public'])->group(function (): void {
    /*
     * PUBLIC HOME FEED.
     *
     * Api\V1\HomeController existed, was imported at the top of this file, and
     * was never given a route — so `GET /api/v1/home` answered 404 while the
     * controller sat in the tree as dead code. Registering it here, behind the
     * same public limiter as the other anonymous GLO surfaces, is what makes
     * the Home widgets consumable by a client that is not the Blade page.
     */
    Route::get('/v1/home', [HomeController::class, 'index'])->name('api.v1.home');

    Route::get('/v1/glo/public/tickets/{reference}/status', [GloController::class, 'publicTicketStatus'])
        ->where('reference', '[A-Za-z0-9_\-]{3,80}')
        ->name('api.v1.glo.public.status');

    // GLO-16/18 public surfaces: sales points + result experience
    // (same limiter — enumeration protection on public lookups).
    Route::get('/v1/glo/sales-points', [GloController::class, 'salesPoints'])
        ->name('api.v1.glo.sales-points.index');
    Route::get('/v1/glo/latest-draw', [GloResultsPageController::class, 'latestDrawApi'])->name('api.v1.glo.latest-draw');
    Route::post('/v1/glo/check-ticket', [GloResultsPageController::class, 'checkTicketApi'])->name('api.v1.glo.check-ticket');

    /*
    | The PRIZE lane, alongside the ticket lane above. Separate route rather
    | than a flag on check-ticket, because this one answers with money: the tier,
    | the gross amount, the stamp duty and the net. It shares the same throttle
    | bucket so a visitor cannot double the public request rate by using both.
    */
    Route::post('/v1/glo/prize-check', [GloResultsPageController::class, 'prizeCheckApi'])
        ->name('api.v1.glo.prize-check');
    Route::get('/v1/lotto/game-types', [ThaiLotteryBettingController::class, 'getGameTypesApi'])->name('api.v1.lotto.game-types');

    // Legacy portal endpoints still used by Blade clients. They remain as
    // compatibility aliases, but are never public: Sanctum establishes the
    // actor and every controller must derive ownership from that actor.
    Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->group(function (): void {
        Route::get('/v1/lotto/user/balance', [ThaiLotteryBettingController::class, 'getUserBalanceApi'])->name('api.v1.lotto.user.balance');
        Route::post('/v1/lotto/bets/place', [ThaiLotteryBettingController::class, 'placeWagersApi'])
            ->middleware(['adult', 'legal.current'])
            ->name('api.v1.lotto.bets.place');
        Route::get('/v1/player/dashboard', \App\Http\Controllers\Api\V1\PlayerDashboardStateController::class)->name('api.v1.player.dashboard');
        Route::get('/v1/player/dashboard/summary', [PlayerDashboardController::class, 'getSummaryApi'])->name('api.v1.player.dashboard.summary');
        Route::get('/v1/player/dashboard/wagers', [PlayerDashboardController::class, 'getRecentWagersApi'])->name('api.v1.player.dashboard.wagers');
        Route::post('/v1/player/dashboard/wagers/{ticketId}/cancel', [PlayerDashboardController::class, 'cancelWagerApi'])
            ->middleware(['adult', 'legal.current'])
            ->name('api.v1.player.dashboard.wagers.cancel');
        Route::get('/v1/wallet/summary', [WalletController::class, 'show'])->name('api.v1.wallet.summary');
        Route::get('/v1/wallet/exchange-rates', [ExchangeRateController::class, 'index'])->name('api.v1.wallet.exchange-rates');
        Route::post('/v1/wallet/deposit', [DepositController::class, 'store'])
            ->middleware(['throttle:deposit', 'adult', 'legal.current'])
            ->name('api.v1.wallet.deposit');
        Route::post('/v1/wallet/withdraw', [WithdrawalController::class, 'store'])
            ->middleware(['throttle:withdrawal', 'adult', 'legal.current'])
            ->name('api.v1.wallet.withdraw');
        Route::get('/v1/deposit/methods', [DepositMethodsPageController::class, 'getDepositMethodsApi'])->name('api.v1.deposit.methods');
        Route::post('/v1/deposit/promptpay/generate', [DepositMethodsPageController::class, 'generatePromptPayApi'])
            ->middleware(['adult', 'legal.current'])
            ->name('api.v1.deposit.promptpay.generate');
        Route::post('/v1/deposit/bank-transfer/intent', [DepositMethodsPageController::class, 'createBankTransferIntentApi'])
            ->middleware(['adult', 'legal.current'])
            ->name('api.v1.deposit.bank-transfer.intent');
        Route::post('/v1/deposit/crypto/address', [DepositMethodsPageController::class, 'generateCryptoDepositApi'])
            ->middleware(['adult', 'legal.current'])
            ->name('api.v1.deposit.crypto.address');
        Route::post('/v1/deposit/verify-slip', [DepositMethodsPageController::class, 'verifySlipApi'])
            ->middleware(['adult', 'legal.current'])
            ->name('api.v1.deposit.verify-slip');
        Route::get('/v1/deposit/status/{depositId}', [DepositController::class, 'show'])->name('api.v1.deposit.status');
        Route::get('/v1/withdrawal/methods', [WithdrawalMethodsPageController::class, 'getWithdrawalMethodsApi'])->name('api.v1.withdrawal.methods');
        Route::post('/v1/withdrawal/request', [WithdrawalController::class, 'store'])
            ->middleware(['throttle:withdrawal', 'adult', 'legal.current'])
            ->name('api.v1.withdrawal.request');
        Route::get('/v1/withdrawal/recent', [WithdrawalController::class, 'index'])->name('api.v1.withdrawal.recent');
        Route::get('/v1/withdrawal/status/{withdrawal}', [WithdrawalController::class, 'show'])->name('api.v1.withdrawal.status');
        Route::get('/v1/player/security/limits', [PlayerSecuritySettingsController::class, 'getLimitsApi'])->name('api.v1.player.security.limits');
        Route::post('/v1/player/security/limits', [PlayerSecuritySettingsController::class, 'updateLimitsApi'])->name('api.v1.player.security.limits.update');
        Route::post('/v1/player/security/self-exclusion', [PlayerSecuritySettingsController::class, 'setSelfExclusionApi'])->name('api.v1.player.security.self-exclusion');
        Route::get('/v1/player/profile', [PlayerProfilePortalController::class, 'getProfileApi'])->name('api.v1.player.profile');
        Route::post('/v1/player/profile/update', [PlayerProfilePortalController::class, 'updateProfileApi'])->name('api.v1.player.profile.update');
        Route::post('/v1/player/profile/password', [PlayerProfilePortalController::class, 'changePasswordApi'])->name('api.v1.player.profile.password');
        Route::post('/v1/player/profile/pin', [PlayerProfilePortalController::class, 'setSecurityPinApi'])->name('api.v1.player.profile.pin');
        Route::post('/v1/player/profile/transfer', [PlayerProfilePortalController::class, 'transferBalanceApi'])
            ->middleware(['adult', 'legal.current'])
            ->name('api.v1.player.profile.transfer');
        Route::post('/v1/player/profile/bank', [PlayerProfilePortalController::class, 'bindBankAccountApi'])
            ->middleware(['adult', 'legal.current'])
            ->name('api.v1.player.profile.bank');
        Route::get('/v1/player/history', [LotteryHistoryPortalController::class, 'getHistoryApi'])->name('api.v1.player.history');
        Route::get('/v1/player/history/{slipId}', [LotteryHistoryPortalController::class, 'getSlipDetailApi'])->name('api.v1.player.history.detail');
        Route::post('/v1/player/history/rebet/{slipId}', [LotteryHistoryPortalController::class, 'rebetSlipApi'])
            ->middleware(['adult', 'legal.current'])
            ->name('api.v1.player.history.rebet');
        Route::post('/v1/player/history/cancel/{slipId}', [LotteryHistoryPortalController::class, 'cancelSlipApi'])
            ->middleware(['adult', 'legal.current'])
            ->name('api.v1.player.history.cancel');
        // My Tickets Center: read-only, owner-scoped. The body is the bare TicketCenterState that the Gold pages render.
        Route::get('/v1/player/tickets', [PlayerTicketCenterController::class, 'index'])
            ->name('api.v1.player.tickets');
        Route::get('/v1/player/tickets/export', [\App\Http\Controllers\Api\V1\PlayerTicketCenterController::class, 'export'])->middleware('throttle:20,1')->name('api.v1.player.tickets.export');
        Route::get('/v1/player/tickets/{ticket}', [PlayerTicketCenterController::class, 'show'])
            ->where('ticket', '[A-Za-z0-9._-]+')
            ->name('api.v1.player.tickets.show');
        Route::get('/v1/player/settings', [PlayerSettingsPortalController::class, 'getAllSettingsApi'])->name('api.v1.player.settings');
        Route::post('/v1/player/settings/general', [PlayerSettingsPortalController::class, 'updateGeneralSettingsApi'])->name('api.v1.player.settings.general');
        Route::post('/v1/player/settings/security', [PlayerSettingsPortalController::class, 'updateSecuritySettingsApi'])->name('api.v1.player.settings.security');
        Route::post('/v1/player/settings/2fa', [PlayerSettingsPortalController::class, 'toggle2faApi'])->name('api.v1.player.settings.2fa');
        Route::post('/v1/player/settings/betting', [PlayerSettingsPortalController::class, 'updateBettingPreferencesApi'])->name('api.v1.player.settings.betting');
        Route::post('/v1/player/settings/notifications', [PlayerSettingsPortalController::class, 'updateNotificationPreferencesApi'])->name('api.v1.player.settings.notifications');
        Route::post('/v1/player/settings/line-notify', [PlayerSettingsPortalController::class, 'bindLineNotifyApi'])->name('api.v1.player.settings.line-notify');
        Route::post('/v1/player/settings/limits', [PlayerSettingsPortalController::class, 'updateResponsibleGamingLimitsApi'])->name('api.v1.player.settings.limits');
        Route::post('/v1/player/settings/self-exclusion', [PlayerSettingsPortalController::class, 'applySelfExclusionApi'])->name('api.v1.player.settings.self-exclusion');
    });

    // Versioned public legal-document reads share the current publication pointer.
    Route::get('/v1/public/terms', [PublicLegalTermsController::class, 'getTermsApi'])->name('api.v1.public.terms');
    Route::get('/v1/public/terms/search', [PublicLegalTermsController::class, 'searchTermsApi'])->name('api.v1.public.terms.search');
    // Public, unauthenticated, and deliberately inert: consent is recorded by the
    // authenticated web flow (POST /legal/consent). This URL answers 501
    // NOT_CONFIGURED so a client can tell "not offered here" from "you are not
    // allowed" (401) - and so an anonymous POST can never write a consent record.
    Route::post('/v1/public/terms/accept', [LegalConsentController::class, 'acceptNotConfiguredApi'])
        ->middleware('throttle:api')
        ->name('api.v1.public.terms.accept');
    Route::get('/v1/public/terms/download', [PublicLegalTermsController::class, 'downloadTermsApi'])->name('api.v1.public.terms.download');
    Route::get('/v1/public/privacy', [PublicLegalPrivacyController::class, 'getPrivacyApi'])->name('api.v1.public.privacy');
    Route::get('/v1/public/privacy/search', [PublicLegalPrivacyController::class, 'searchPrivacyApi'])->name('api.v1.public.privacy.search');
    Route::post('/v1/public/privacy/dsar-request', [PublicLegalPrivacyController::class, 'dsarRequestApi'])->name('api.v1.public.privacy.dsar');
    Route::get('/v1/public/privacy/download', [PublicLegalPrivacyController::class, 'downloadPrivacyApi'])->name('api.v1.public.privacy.download');
    Route::get('/v1/glo/results', [GloController::class, 'publicResults'])
        ->name('api.v1.glo.results.current');
    Route::get('/v1/glo/results/history', [GloController::class, 'publicResultHistory'])
        ->name('api.v1.glo.results.history');
    Route::get('/v1/glo/results/check/{number}', [GloController::class, 'publicCheckSixDigit'])
        ->where('number', '\d{6}')
        ->name('api.v1.glo.results.check');
    Route::post('/v1/glo/results/check', [GloController::class, 'publicCheckSixDigit'])
        ->name('api.v1.glo.results.check.post');
    Route::get('/v1/glo/results/sheet', [GloController::class, 'publicResultSheet'])
        ->name('api.v1.glo.results.sheet');
    Route::post('/v1/glo/results/datamatrix', [GloController::class, 'verifyDataMatrix'])
        ->name('api.v1.glo.results.datamatrix');
    Route::get('/v1/glo/results/live', [GloController::class, 'liveDrawStatus'])
        ->name('api.v1.glo.results.live');
    Route::get('/v1/glo/results/replay', [GloController::class, 'replayStatus'])
        ->name('api.v1.glo.results.replay');
    // Path-style single-draw lookup (?draw= also works on /results).
    Route::get('/v1/glo/results/{draw}', [GloController::class, 'publicResultByDraw'])
        ->where('draw', '[A-Za-z0-9_\-]{1,40}')
        ->name('api.v1.glo.results.show');
});

/*
|--------------------------------------------------------------------------
| PROMPT 5: public National Lottery JSON surface
|--------------------------------------------------------------------------
|
| A SEPARATE LANE from /v1/glo/results above. Different tables, different
| controller, different limiter, different projection. Nothing here reads a
| glo_* table and nothing there reads a national_lottery_* one.
|
| ORDER IS LOAD-BEARING: /results/year/{year} is declared before
| /results/{draw}, so the literal segment cannot be captured by the wildcard.
|
| The three read endpoints use the generic 'api' limiter; /search uses the
| dedicated 'national-result-search' limiter, because the six-digit space is
| enumerable and the generic ceiling is sized for ordinary traffic.
*/
Route::prefix('v1/national-lottery')
    ->name('api.v1.national-lottery.')
    ->group(function (): void {
        Route::get('/results', [NationalLotteryController::class, 'index'])
            ->middleware('throttle:api')
            ->name('results.index');

        Route::get('/results/year/{year}', [NationalLotteryController::class, 'year'])
            ->where('year', '[0-9]{1,4}')
            ->middleware('throttle:api')
            ->name('results.year');

        Route::get('/search', [NationalLotteryController::class, 'search'])
            ->middleware('throttle:national-result-search')
            ->name('search');

        Route::get('/results/{draw}', [NationalLotteryController::class, 'show'])
            ->where('draw', '[A-Za-z0-9\-]{1,40}')
            ->middleware('throttle:api')
            ->name('results.show');
    });

/*
|--------------------------------------------------------------------------
| PROMPT 6: public Weekly Lottery JSON surface
|--------------------------------------------------------------------------
|
| A SEPARATE LANE from /v1/glo/results and /v1/national-lottery. Different
| tables, different controller, different limiter, different projection.
|
| ORDER IS LOAD-BEARING: /results/year/{year} is declared before
| /results/{draw}, so the literal segment cannot be captured by the wildcard.
|
| The three read endpoints use the generic 'api' limiter; /search uses the
| dedicated 'weekly-result-search' limiter, because the six-digit space is
| enumerable and the generic ceiling is sized for ordinary traffic.
*/
Route::prefix('v1/weekly-lottery')
    ->name('api.v1.weekly-lottery.')
    ->group(function (): void {
        Route::get('/results', [WeeklyLotteryController::class, 'index'])
            ->middleware('throttle:api')
            ->name('results.index');

        Route::get('/results/year/{year}', [WeeklyLotteryController::class, 'year'])
            ->where('year', '[0-9]{1,4}')
            ->middleware('throttle:api')
            ->name('results.year');

        Route::get('/search', [WeeklyLotteryController::class, 'search'])
            ->middleware('throttle:weekly-result-search')
            ->name('search');

        Route::get('/results/{draw}', [WeeklyLotteryController::class, 'show'])
            ->where('draw', '[A-Za-z0-9\-]{1,40}')
            ->middleware('throttle:api')
            ->name('results.show');
    });

/*
|--------------------------------------------------------------------------
| PROMPT 8: public Bingo / Mega Lottery JSON surface
|--------------------------------------------------------------------------
|
| A SEPARATE LANE from /v1/glo/results, /v1/national-lottery and
| /v1/weekly-lottery. Same shape, different data, no shared table.
|
| Every route is a public GET carrying throttle:api, except /search, which
| carries the dedicated 'bingo-result-search' limiter because a six-digit
| space is enumerable. The projection exposes published result fields and
| provenance-safe metadata only: no token, no endpoint, no internal id, no
| importer detail.
|
*/
Route::prefix('v1/bingo-lottery')
    ->name('api.v1.bingo-lottery.')
    ->group(function (): void {
        Route::get('/results', [BingoLotteryController::class, 'index'])
            ->middleware('throttle:api')
            ->name('results.index');

        Route::get('/results/year/{year}', [BingoLotteryController::class, 'year'])
            ->where('year', '[0-9]{1,4}')
            ->middleware('throttle:api')
            ->name('results.year');

        Route::get('/search', [BingoLotteryController::class, 'search'])
            ->middleware('throttle:bingo-result-search')
            ->name('search');

        Route::get('/results/{draw}', [BingoLotteryController::class, 'show'])
            ->where('draw', '[A-Za-z0-9\-]{1,40}')
            ->middleware('throttle:api')
            ->name('results.show');
    });

/*
|--------------------------------------------------------------------------
| PROMPT 9: public PCSO Lottery JSON surface
|--------------------------------------------------------------------------
|
| Same four-route shape as the sibling lanes, different data, no shared
| table. The projection carries the draw TIME alongside the date, because in
| this lane a date alone does not identify a draw.
|
| No token, no endpoint, no internal id, no importer detail.
|
*/

Route::prefix('v1/pcso-lottery')
    ->name('api.v1.pcso-lottery.')
    ->group(function (): void {
        Route::get('/results', [PcsoLotteryController::class, 'index'])
            ->middleware('throttle:api')
            ->name('results.index');

        Route::get('/results/year/{year}', [PcsoLotteryController::class, 'year'])
            ->where('year', '[0-9]{1,4}')
            ->middleware('throttle:api')
            ->name('results.year');

        Route::get('/search', [PcsoLotteryController::class, 'search'])
            ->middleware('throttle:pcso-result-search')
            ->name('search');

        Route::get('/results/{draw}', [PcsoLotteryController::class, 'show'])
            ->where('draw', '[A-Za-z0-9\-]{1,40}')
            ->middleware('throttle:api')
            ->name('results.show');
    });

Route::prefix('v1')
    ->name('api.v1.')
    ->group(function (): void {
        // PROMPT 3: public fee schedule (config-driven; no user-specific fees).
        Route::get('/fees', [PublicServicePagesController::class, 'feesApi'])
            ->middleware('throttle:api')
            ->name('fees.index');

        // Fee-preview (fees parity batch): server-authoritative calculation of
        // one public fee against a base amount. Anonymous by design — it
        // discloses nothing beyond the already-public schedule — but carries
        // the standard per-minute API limiter because it is a compute
        // endpoint. The request accepts ONLY category, an optional provider
        // and the base amount; any client-supplied fee amount is ignored
        // before the service is ever reached, and the returned figure is
        // exclusively the server's own bcmath result.
        Route::post('/fees/preview', [PublicServicePagesController::class, 'feesPreview'])
            ->middleware('throttle:api')
            ->name('fees.preview');

        // PROMPT 4: public discount catalogue (published rules only, server
        // computed). Same projection the /discounts page renders, so the JSON
        // surface cannot drift from the HTML one.
        Route::get('/discounts', [LottoDiscountController::class, 'indexApi'])
            ->middleware('throttle:api')
            ->name('discounts.index');

        // PROMPT 4: public prize verification. Carries the dedicated
        // enumeration limiter, not the generic api one.
        Route::post('/prize-verification', [PrizeVerificationController::class, 'verify'])
            ->middleware('throttle:ticket-verification')
            ->name('prize-verification.verify');

        // Universal latest-result lookup across the public lanes (national,
        // weekly, bingo|mega, pcso). Public and read-only: it serves the same
        // projection the per-lane result pages render.
        Route::get('/results/{lane}/latest', [\App\Http\Controllers\Api\V1\ResultController::class, 'latest'])
            ->where('lane', '[A-Za-z]{3,16}')
            ->middleware('throttle:api')
            ->name('results.latest');
    });

Route::prefix('v1')
    ->name('api.v1.')
    ->middleware(['auth:sanctum', 'active', 'throttle:api'])
    ->group(function (): void {

        // The purchase route. The only mutating endpoint in this phase, and the
        // only one carrying the tighter `throttle:bet` limiter.
        Route::post('/bets/purchase', [BetPurchaseController::class, 'store'])
            ->middleware(['throttle:bet', 'adult', 'legal.current', \App\Http\Middleware\RejectLaneDrawOnGenericPurchase::class])
            ->name('bets.purchase');

        // Multi-selection slip and permutation (กลับเลข) purchasing. Both run
        // selections through the single-bet pipeline sequentially, so they
        // inherit its money rules — and its tighter limiter.
        Route::post('/bets/quote', [BulkBetController::class, 'quote'])
            ->name('bets.quote');
        Route::post('/bets/purchase-bulk', [BulkBetController::class, 'purchase'])
            ->middleware(['throttle:bet', 'adult', 'legal.current', \App\Http\Middleware\RejectLaneDrawOnGenericPurchase::class])
            ->name('bets.purchase-bulk');
        Route::post('/bets/permutations/preview', [BulkBetController::class, 'previewPermutation'])
            ->name('bets.permutations.preview');
        Route::post('/bets/permutations/purchase', [BulkBetController::class, 'purchasePermutation'])
            ->middleware(['throttle:bet', 'adult', 'legal.current', \App\Http\Middleware\RejectLaneDrawOnGenericPurchase::class])
            ->name('bets.permutations.purchase');

        // POS terminal sale: an agent issues lottery tickets for walk-in
        // customers. It runs the same bulk-bet pipeline as /bets/purchase-bulk,
        // so it carries the same money-rule middleware and limiter. The caller
        // must own an active agent account (verified in the service, never
        // trusted from the payload) and every sale needs an idempotency_key, so
        // a terminal retry replays the sale instead of charging twice.
        Route::post('/agent/pos/tickets', [\App\Http\Controllers\Api\V1\Agent\AgentPosController::class, 'issue'])
            ->middleware(['throttle:bet', 'adult', 'legal.current'])
            ->name('agent.pos.issue');

        // Cancellation and amendment of the caller's own bet. The {bet}
        // identifier carries the same conservative constraint as the read
        // endpoints; ownership is enforced by the services' user-scoped
        // resolution (a foreign bet is a 404, indistinguishable from unknown).
        Route::post('/bets/{bet}/cancel', [BetCancellationController::class, 'store'])
            ->where('bet', '[A-Za-z0-9-]{1,64}')
            ->middleware(['adult', 'legal.current'])
            ->name('bets.cancel');
        Route::post('/bets/{bet}/amend', [BetAmendmentController::class, 'store'])
            ->where('bet', '[A-Za-z0-9-]{1,64}')
            ->middleware(['throttle:bet', 'adult', 'legal.current'])
            ->name('bets.amend');

        /*
        |------------------------------------------------------------------
        | Digit games (Batch 2)
        |------------------------------------------------------------------
        |
        | Registered in the SAME middleware group as the existing bet
        | routes, so a game bet inherits the identical auth, active-user,
        | throttle, adult and legal-consent floor as every other purchase.
        | A new lane with a weaker floor is how a purchase bypass appears.
        |
        */
        Route::get('/games', [\App\Http\Controllers\Api\V1\LotteryGameController::class, 'index'])
            ->name('games.index');
        Route::get('/games/{code}', [\App\Http\Controllers\Api\V1\LotteryGameController::class, 'show'])
            ->where('code', '[a-z0-9_]{1,64}')
            ->name('games.show');
        Route::get('/games/{code}/upcoming', [\App\Http\Controllers\Api\V1\LotteryGameController::class, 'upcoming'])
            ->where('code', '[a-z0-9_]{1,64}')
            ->name('games.upcoming');

        Route::post('/games/{code}/bets/quote', [\App\Http\Controllers\Api\V1\GameBetController::class, 'quote'])
            ->where('code', '[a-z0-9_]{1,64}')
            ->middleware(['throttle:bet'])
            ->name('games.bets.quote');
        Route::post('/games/{code}/bets', [\App\Http\Controllers\Api\V1\GameBetController::class, 'store'])
            ->where('code', '[a-z0-9_]{1,64}')
            ->middleware(['throttle:bet', 'adult', 'legal.current'])
            ->name('games.bets.store');

        // A slip: several lines of one game in one request. Each line is its own audited placement (the same one
        // POST /games/{code}/bets makes) and is reported line by line, so a slip with refused lines is a normal
        // response, not an error. The floor is the single placement's: throttle, adult, current legal consent.
        Route::post('/games/{code}/bets/bulk/quote', [\App\Http\Controllers\Api\V1\GameSlipController::class, 'quote'])
            ->where('code', '[a-z0-9_]{1,64}')
            ->middleware(['throttle:bet'])
            ->name('games.bets.bulk.quote');
        Route::post('/games/{code}/bets/bulk', [\App\Http\Controllers\Api\V1\GameSlipController::class, 'store'])
            ->where('code', '[a-z0-9_]{1,64}')
            ->middleware(['throttle:bet', 'adult', 'legal.current'])
            ->name('games.bets.bulk.store');

        Route::get('/games/{code}/results/latest', [\App\Http\Controllers\Api\V1\GameResultController::class, 'latest'])
            ->where('code', '[a-z0-9_]{1,64}')
            ->name('games.results.latest');
        Route::get('/games/{code}/results', [\App\Http\Controllers\Api\V1\GameResultController::class, 'history'])
            ->where('code', '[a-z0-9_]{1,64}')
            ->name('games.results');
        // The calendar is its own resource beside the results feed, not a filter of it: it
        // answers "what is scheduled, and what is still owed a result", which the history
        // endpoint deliberately cannot (it serves published results only).
        Route::get('/games/{code}/calendar', [\App\Http\Controllers\Api\V1\GameResultController::class, 'calendar'])
            ->where('code', '[a-z0-9_]{1,64}')
            ->name('games.calendar');


        // Ticket verification (owner-scoped detail) and share links.
        Route::post('/tickets/verify', [TicketVerificationController::class, 'verify'])
            ->name('tickets.verify');
        Route::post('/tickets/{ticket}/share', [TicketVerificationController::class, 'share'])
            ->where('ticket', '[A-Za-z0-9-]{1,64}')
            ->name('tickets.share');
        Route::delete('/tickets/shares/{share}', [TicketVerificationController::class, 'revokeShare'])
            ->whereNumber('share')
            ->name('tickets.shares.revoke');

        // Read endpoints. Both accept either the numeric id or the uuid, and both
        // resolve it inside a query already scoped to the authenticated user.
        //
        // The {bet} and {ticket} parameters are constrained to a conservative
        // character class at the route level. This is not the authorization check -
        // that is the user-scoped query plus the existing policy inside the
        // controller - it simply means a hostile identifier never reaches the query
        // builder in the first place.
        Route::get('/bets/{bet}', [BetController::class, 'show'])
            ->where('bet', '[A-Za-z0-9-]{1,64}')
            ->name('bets.show');

        Route::get('/bets/{bet}/status', [BetController::class, 'status'])
            ->where('bet', '[A-Za-z0-9-]{1,64}')
            ->name('bets.status');

        // Player reads: paginated own bets and own tickets. Both scoped to the
        // authenticated user inside the controller.
        Route::get('/bets', [BetController::class, 'index'])->name('bets.index');
        Route::get('/tickets', [TicketController::class, 'index'])->name('tickets.index');

        Route::get('/tickets/{ticket}', [TicketController::class, 'show'])
            ->where('ticket', '[A-Za-z0-9-]{1,64}')
            ->name('tickets.show');

        // Lottery draws and published official results.
        Route::get('/draws', [DrawController::class, 'index'])->name('draws.index');
        Route::get('/draws/current', [DrawController::class, 'current'])->name('draws.current');
        Route::get('/draws/{draw}', [DrawController::class, 'show'])
            ->where('draw', '[A-Za-z0-9-]{1,64}')
            ->name('draws.show');
        Route::get('/draws/{draw}/results', [DrawController::class, 'results'])
            ->where('draw', '[A-Za-z0-9-]{1,64}')
            ->name('draws.results');

        // Wallet balance and transaction history.
        Route::get('/wallet', [WalletController::class, 'show'])->name('wallet.show');
        Route::get('/wallet/transactions', [WalletController::class, 'transactions'])->name('wallet.transactions');

        // Batch 1 — Player-account self-service endpoints (/api/v1/me/*)
        // Registered in the SAME middleware group as WalletController:
        // GET  /me/cashback                              POST /me/cashback/claim
        // GET  /me/rewards/catalog                       POST /me/rewards/{item}/claim
        // GET  /me/rewards/history                       GET  /me/vip/progress
        // GET  /me/security/login-history                GET  /me/security/login-summary
        // GET/POST /me/bank-accounts  PATCH /me/bank-accounts/{id}/default  DELETE /me/bank-accounts/{id}
        // GET  /me/referral-center                       POST /me/referral-center/payout-requests
        // GET  /me/dashboard-summary
        Route::get('/me/cashback', [CashbackController::class, 'show'])->name('me.cashback.show');
        Route::post('/me/cashback/claim', [CashbackController::class, 'claim'])->name('me.cashback.claim');

        Route::get('/me/rewards/catalog', [RewardController::class, 'catalog'])->name('me.rewards.catalog');
        Route::post('/me/rewards/{item}/claim', [RewardController::class, 'claim'])
            ->where('item', '[A-Za-z0-9_-]{1,64}')
            ->name('me.rewards.claim');
        Route::get('/me/rewards/history', [RewardController::class, 'history'])->name('me.rewards.history');
        Route::get('/me/vip/progress', [RewardController::class, 'vipProgress'])->name('me.vip.progress');

        Route::get('/me/security/login-history', [LoginHistoryController::class, 'index'])->name('me.security.login-history');
        Route::get('/me/security/login-summary', [LoginHistoryController::class, 'summary'])->name('me.security.login-summary');

        Route::get('/me/bank-accounts', [BankAccountController::class, 'index'])->name('me.bank-accounts.index');
        Route::post('/me/bank-accounts', [BankAccountController::class, 'store'])->name('me.bank-accounts.store');
        Route::patch('/me/bank-accounts/{id}/default', [BankAccountController::class, 'setDefault'])
            ->whereNumber('id')
            ->name('me.bank-accounts.default');
        Route::delete('/me/bank-accounts/{id}', [BankAccountController::class, 'destroy'])
            ->whereNumber('id')
            ->name('me.bank-accounts.destroy');

        Route::get('/me/referral-center', [ReferralCenterController::class, 'show'])->name('me.referral-center.show');
        Route::post('/me/referral-center/payout-requests', [ReferralCenterController::class, 'requestPayout'])
            ->middleware(['throttle:withdrawal', 'adult', 'legal.current'])
            ->name('me.referral-center.payout-requests.store');

        Route::get('/me/dashboard-summary', [DashboardSummaryController::class, 'show'])->name('me.dashboard.summary');

        // Mobile-app parity batch. Member self-service endpoints that existed only
        // on the session-authenticated web surface (or not at all) and are now
        // reachable with a token. All of them are self-scoped to the token owner.
        // GET  /account/grade/history                    POST /account/grade/refresh
        // GET  /wallet/transactions/{transaction}
        // GET  /me/analytics/betting
        // GET  /me/support/cases                         POST /me/support/cases
        // GET  /me/support/cases/{reference}             POST /me/support/cases/{reference}/reply
        // POST /me/push-tokens                           POST /me/push-tokens/revoke
        // GET  /me/coupons                               POST /me/coupons/redeem
        // POST /me/testimonials
        // Unnamed throttles carry a prefix so each feature keeps its own counter;
        // without one, every "throttle:N,M" route of a member shares a single bucket.
        // The {reference} constraint is the web portal's own ([A-Za-z0-9_-]{1,120}).
        Route::get('/account/grade/history', [AccountGradeHistoryController::class, 'index'])
            ->middleware('throttle:account-grade')
            ->name('account.grade.history');
        Route::post('/account/grade/refresh', [AccountGradeHistoryController::class, 'refresh'])
            ->middleware('throttle:account-grade')
            ->name('account.grade.refresh');

        Route::get('/wallet/transactions/{transaction}', [WalletTransactionController::class, 'show'])
            ->where('transaction', '[A-Za-z0-9_.:\-]{1,64}')
            ->name('wallet.transactions.show');

        Route::get('/me/analytics/betting', [BettingAnalyticsController::class, 'show'])->name('me.analytics.betting');

        Route::get('/me/support/cases', [SupportCaseController::class, 'index'])->name('me.support.cases.index');
        Route::post('/me/support/cases', [SupportCaseController::class, 'store'])
            ->middleware('throttle:6,1,support-write')
            ->name('me.support.cases.store');
        Route::get('/me/support/cases/{reference}', [SupportCaseController::class, 'show'])
            ->where('reference', '[A-Za-z0-9_-]{1,120}')
            ->name('me.support.cases.show');
        Route::post('/me/support/cases/{reference}/reply', [SupportCaseController::class, 'reply'])
            ->where('reference', '[A-Za-z0-9_-]{1,120}')
            ->middleware('throttle:6,1,support-write')
            ->name('me.support.cases.reply');

        Route::post('/me/push-tokens', [PushTokenController::class, 'store'])
            ->middleware('throttle:20,1,push-token')
            ->name('me.push-tokens.store');
        Route::post('/me/push-tokens/revoke', [PushTokenController::class, 'revoke'])
            ->middleware('throttle:20,1,push-token')
            ->name('me.push-tokens.revoke');

        Route::get('/me/coupons', [CouponController::class, 'index'])->name('me.coupons.index');
        Route::post('/me/coupons/redeem', [CouponController::class, 'redeem'])
            ->middleware(['throttle:10,1,coupon-redeem', 'adult', 'legal.current'])
            ->name('me.coupons.redeem');

        Route::post('/me/testimonials', [TestimonialController::class, 'store'])
            ->middleware('throttle:5,1,testimonial-submit')
            ->name('me.testimonials.store');

        // Profile and password.
        Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
        Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');

        // KYC status and document upload.
        Route::get('/kyc/status', [KycController::class, 'status'])->name('kyc.status');
        Route::post('/kyc/upload', [KycController::class, 'upload'])
            ->middleware(['throttle:account-verification', 'legal.current'])
            ->name('kyc.upload');

        // Responsible gaming limits and self-exclusion.
        Route::get('/responsible-gaming', [ResponsibleGamingController::class, 'show'])->name('responsible-gaming.show');
        Route::put('/responsible-gaming/limits', [ResponsibleGamingController::class, 'updateLimits'])->name('responsible-gaming.limits');
        Route::post('/responsible-gaming/self-exclude', [ResponsibleGamingController::class, 'selfExclude'])->name('responsible-gaming.self-exclude');
        // Batch-14 server-authoritative lanes (additive; legacy lanes above stay).
        Route::post('/responsible-gaming/limits/pronounce', [ResponsibleGamingController::class, 'pronounceLimit'])->name('responsible-gaming.limits.pronounce');
        Route::post('/responsible-gaming/self-exclusion', [ResponsibleGamingController::class, 'requestSelfExclusion'])->name('responsible-gaming.self-exclusion.request');
        Route::get('/responsible-gaming/reality-checks', [ResponsibleGamingController::class, 'realityChecks'])->name('responsible-gaming.reality-checks.index');
        Route::post('/responsible-gaming/reality-checks/acknowledge', [ResponsibleGamingController::class, 'acknowledgeRealityCheck'])->name('responsible-gaming.reality-checks.acknowledge');
        Route::get('/responsible-gaming/protection-state', [ResponsibleGamingController::class, 'protectionState'])->name('responsible-gaming.protection-state');
        // Account security lane (batch-15): MFA, sessions, devices, ledger.
        Route::post('/security/mfa/challenge', [SecurityController::class, 'challengeMfa'])->name('security.mfa.challenge');
        Route::post('/security/mfa/verify', [SecurityController::class, 'verifyMfa'])->name('security.mfa.verify');
        // TOTP authenticator enrollment and step-up (Audit §E5). Backed by TotpMfaEnrollmentService
        // (pending-enrollment row, replay-protected time steps, single-use recovery codes) and always
        // scoped to the authenticated user. Per-route limiters because every code endpoint is a
        // brute-force target. The quarantined legacy verifier is NOT mounted.
        Route::get('/security/totp', [TotpMfaController::class, 'status'])->name('security.totp.status');
        Route::post('/security/totp/enroll', [TotpMfaController::class, 'enroll'])
            ->middleware('throttle:6,1')
            ->name('security.totp.enroll');
        Route::post('/security/totp/confirm', [TotpMfaController::class, 'confirm'])
            ->middleware('throttle:10,1')
            ->name('security.totp.confirm');
        Route::post('/security/totp/verify', [TotpMfaController::class, 'verify'])
            ->middleware('throttle:10,1')
            ->name('security.totp.verify');
        Route::post('/security/totp/recovery', [TotpMfaController::class, 'verifyRecoveryCode'])
            ->middleware('throttle:5,1')
            ->name('security.totp.recovery');
        Route::post('/security/totp/disable', [TotpMfaController::class, 'destroy'])
            ->middleware('throttle:5,1')
            ->name('security.totp.disable');
        Route::get('/security/sessions', [SecurityController::class, 'sessions'])->name('security.sessions.index');
        Route::delete('/security/sessions/{reference}', [SecurityController::class, 'revokeSession'])->name('security.sessions.revoke');
        Route::post('/security/devices/trust', [SecurityController::class, 'trustDevice'])->name('security.devices.trust');
        Route::delete('/security/devices/{fingerprint}', [SecurityController::class, 'revokeDevice'])->name('security.devices.revoke');
        Route::get('/security/events', [SecurityController::class, 'eventsSummary'])->name('security.events.summary');
        // Transactional notifications (batch-16).
        Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
        Route::get('/notifications/preferences', [NotificationController::class, 'preferences'])->name('notifications.preferences.index');
        Route::put('/notifications/preferences', [NotificationController::class, 'writePreference'])->name('notifications.preferences.write');
        Route::get('/notifications/status/{fingerprint}', [NotificationController::class, 'status'])->name('notifications.status');

        /*
        |----------------------------------------------------------------------
        | BATCH 3 — PLAYER EXPERIENCE (additive)
        |----------------------------------------------------------------------
        |
        | Mounted under an explicit /me prefix rather than alongside the existing
        | /bets, /wallet, /profile and /notifications endpoints. Those endpoints
        | are live and consumed; changing their shape would be a breaking change,
        | and shadowing them would make route precedence decide what a client
        | gets. Both surfaces read the same rows and the same services.
        |
        | Every route here is authenticated by this group's 'auth:sanctum' +
        | 'active' + 'throttle:api', the same middleware as the rest of the batch:
        | no new auth mechanism, no widened scope.
        |
        | READ-ONLY except four: adding/removing/clearing slip items and
        | confirming. Those write only the draft tables (BetSlipService) and, for
        | confirm, delegate every money movement to the existing Batch-4.3
        | purchase pipeline inside one transaction.
        |
        */

        // --- Draft bet slip ---------------------------------------------------
        Route::get('/me/bet-slip', [BetSlipController::class, 'show'])->name('me.bet-slip.show');
        Route::post('/me/bet-slip/items', [BetSlipController::class, 'addItem'])
            ->middleware('throttle:bet')
            ->name('me.bet-slip.items.store');
        Route::delete('/me/bet-slip/items/{item}', [BetSlipController::class, 'removeItem'])
            ->whereNumber('item')
            ->name('me.bet-slip.items.destroy');
        Route::delete('/me/bet-slip', [BetSlipController::class, 'clear'])->name('me.bet-slip.clear');
        // Confirm carries the tighter bet limiter and the adult + legal gates: it
        // is the one route on this surface that can move money.
        Route::post('/me/bet-slip/confirm', [BetSlipController::class, 'confirm'])
            ->middleware(['throttle:bet', 'adult', 'legal.current'])
            ->name('me.bet-slip.confirm');

        // --- My bets ----------------------------------------------------------
        // 'counts' is declared before '{bet}' so the literal wins the match.
        Route::get('/me/bets/counts', [MyBetsController::class, 'counts'])->name('me.bets.counts');
        Route::get('/me/bets', [MyBetsController::class, 'index'])->name('me.bets.index');
        Route::get('/me/bets/{bet}', [MyBetsController::class, 'show'])
            ->where('bet', '[A-Za-z0-9-]{1,64}')
            ->name('me.bets.show');

        // --- Wallet overview + feed (read-only) -------------------------------
        Route::get('/me/wallet/overview', [WalletOverviewController::class, 'overview'])->name('me.wallet.overview');
        Route::get('/me/wallet/transactions', [WalletOverviewController::class, 'transactions'])->name('me.wallet.transactions');

        // --- Profile overview (masked) ----------------------------------------
        Route::get('/me/profile/overview', [ProfileOverviewController::class, 'show'])->name('me.profile.overview');

        // --- Security overview + alerts (read-only) ---------------------------
        Route::get('/me/security/overview', [PlayerSecurityOverviewController::class, 'overview'])->name('me.security.overview');
        Route::get('/me/security/alerts', [PlayerSecurityOverviewController::class, 'alerts'])->name('me.security.alerts');

        // --- Notification preferences (category matrix) -----------------------
        Route::get('/me/notification-preferences', [NotificationPreferenceController::class, 'show'])
            ->name('me.notification-preferences.show');
        Route::put('/me/notification-preferences', [NotificationPreferenceController::class, 'update'])
            ->name('me.notification-preferences.update');

        // --- Support conversations (existing chat stack) ----------------------
        Route::get('/me/support/conversations', [SupportConversationController::class, 'index'])
            ->name('me.support.conversations.index');
        Route::post('/me/support/conversations', [SupportConversationController::class, 'store'])
            ->name('me.support.conversations.store');
        Route::get('/me/support/conversations/{id}/messages', [SupportConversationController::class, 'messages'])
            ->where('id', '[A-Za-z0-9-]{1,64}')
            ->name('me.support.conversations.messages.index');
        Route::post('/me/support/conversations/{id}/messages', [SupportConversationController::class, 'sendMessage'])
            ->where('id', '[A-Za-z0-9-]{1,64}')
            ->name('me.support.conversations.messages.store');
        Route::post('/me/support/conversations/{id}/rating', [SupportConversationController::class, 'rate'])
            ->where('id', '[A-Za-z0-9-]{1,64}')
            ->name('me.support.conversations.rating');

        // --- Promotions (read-only) -------------------------------------------
        Route::get('/me/promotions/active', [ActivePromotionsController::class, 'index'])->name('me.promotions.active');

        // --- Responsible gaming summary (read-only; writes stay where they are)
        Route::get('/me/responsible-gaming/summary', [ComplianceController::class, 'responsibleGamingSummary'])
            ->name('me.responsible-gaming.summary');

        // GLO official reference surface. Read-only: the prize ladder, one draw's
        // recorded official numbers, and the 6-digit ticket checker. A winning
        // check is reported, never credited — the physical GLO ticket is paid in
        // person, not through the wallet.
        Route::get('/glo/prizes', [GloController::class, 'prizes'])->name('glo.prizes');
        Route::get('/glo/draws/{draw}', [GloController::class, 'draw'])
            ->where('draw', '[A-Za-z0-9-]{1,64}')
            ->name('glo.draw');

        // GLO-11 freeze mutations (permission-gated, default deny via glo.permission).
        Route::post('/glo/tickets/{ticket}/freeze', [GloController::class, 'requestFreeze'])
            ->middleware('glo.permission:'.AdminAccess::REQUEST_GLO_FREEZES)
            ->name('glo.tickets.freeze');
        Route::post('/glo/freezes/{freeze}/review', [GloController::class, 'reviewFreeze'])
            ->middleware('glo.permission:'.AdminAccess::REVIEW_GLO_FREEZES)
            ->name('glo.freezes.review');
        Route::post('/glo/freezes/{freeze}/approve', [GloController::class, 'approveFreeze'])
            ->middleware('glo.permission:'.AdminAccess::REVIEW_GLO_FREEZES)
            ->name('glo.freezes.approve');
        Route::post('/glo/freezes/{freeze}/reject', [GloController::class, 'rejectFreeze'])
            ->middleware('glo.permission:'.AdminAccess::REVIEW_GLO_FREEZES)
            ->name('glo.freezes.reject');
        Route::post('/glo/freezes/{freeze}/release', [GloController::class, 'releaseFreeze'])
            ->middleware('glo.permission:'.AdminAccess::REVIEW_GLO_FREEZES)
            ->name('glo.freezes.release');

        // GLO-12/14 claim mutations (401/403 default deny; claimant may submit own claim).
        Route::post('/glo/claims', [GloController::class, 'submitClaim'])
            ->middleware(['adult', 'legal.current'])
            ->name('glo.claims.store');
        Route::get('/glo/claims/{claim}', [GloController::class, 'claim'])->name('glo.claims.show');
        Route::post('/glo/claims/{claim}/review', [GloController::class, 'reviewClaim'])
            ->middleware('glo.permission:'.AdminAccess::MANAGE_GLO_PRIZE_CLAIMS)
            ->name('glo.claims.review');
        Route::post('/glo/claims/{claim}/approve', [GloController::class, 'approveClaim'])
            ->middleware('glo.permission:'.AdminAccess::MANAGE_GLO_PRIZE_CLAIMS)
            ->name('glo.claims.approve');
        Route::post('/glo/claims/{claim}/reject', [GloController::class, 'rejectClaim'])
            ->middleware('glo.permission:'.AdminAccess::MANAGE_GLO_PRIZE_CLAIMS)
            ->name('glo.claims.reject');
        Route::post('/glo/claims/{claim}/pay', [GloController::class, 'payClaim'])
            ->middleware('glo.permission:'.AdminAccess::EXECUTE_GLO_PRIZE_PAYMENTS)
            ->name('glo.claims.pay');
        Route::post('/glo/claims/{claim}/cancel', [GloController::class, 'cancelClaim'])
            ->middleware(['adult', 'legal.current'])
            ->name('glo.claims.cancel');

        // GLO-17 authenticated user: saved tickets + own notification deliveries.
        Route::get('/glo/me/tickets', [GloController::class, 'listMySavedTickets'])->name('glo.me.tickets');
        Route::post('/glo/me/tickets/{ticket}/save', [GloController::class, 'saveMyTicket'])
            ->where('ticket', '\d+')
            ->name('glo.me.tickets.save');
        Route::delete('/glo/me/tickets/{ticket}/save', [GloController::class, 'removeMySavedTicket'])
            ->where('ticket', '\d+')
            ->name('glo.me.tickets.unsave');
        Route::get('/glo/me/notifications', [GloController::class, 'myGloNotifications'])->name('glo.me.notifications');

        // GLO-15/16 dealer e-Service (dealer is a user with a GloDealer profile).
        Route::get('/glo/dealer/profile', [GloController::class, 'dealerProfile'])->name('glo.dealer.profile');
        Route::get('/glo/dealer/history', [GloController::class, 'dealerHistory'])->name('glo.dealer.history');
        Route::post('/glo/dealer/change-requests', [GloController::class, 'submitDealerChangeRequest'])->name('glo.dealer.change-requests.store');
        Route::get('/glo/dealer/change-requests', [GloController::class, 'dealerChangeRequests'])->name('glo.dealer.change-requests.index');
        Route::post('/glo/dealer/sales-location', [GloController::class, 'updateDailySalesLocation'])->name('glo.dealer.sales-location');

        // Operator review (permission middleware — default deny).
        Route::get('/glo/operator/dealer-requests', [GloController::class, 'operatorDealerRequests'])
            ->middleware('glo.permission:'.AdminAccess::REVIEW_GLO_DEALER_REQUESTS)
            ->name('glo.operator.dealer-requests.index');
        Route::post('/glo/operator/dealer-requests/{reference}/approve', [GloController::class, 'operatorApproveDealerRequest'])
            ->where('reference', '[A-Za-z0-9\-]{6,40}')
            ->middleware('glo.permission:'.AdminAccess::REVIEW_GLO_DEALER_REQUESTS)
            ->name('glo.operator.dealer-requests.approve');
        Route::post('/glo/operator/dealer-requests/{reference}/reject', [GloController::class, 'operatorRejectDealerRequest'])
            ->where('reference', '[A-Za-z0-9\-]{6,40}')
            ->middleware('glo.permission:'.AdminAccess::REVIEW_GLO_DEALER_REQUESTS)
            ->name('glo.operator.dealer-requests.reject');
    });

/*
|--------------------------------------------------------------------------
| Deposits (added for the payment-gateway surface)
|--------------------------------------------------------------------------
|
| The player-facing deposit endpoints behind the same authenticated stack as
| the rest of the surface. The contract: POST /deposits initiates a deposit
| and returns a pending record plus the gateway checkout payload; GET
| /deposits/{id} returns one of the caller's own deposits (by id, uuid or
| reference number) scoped to the authenticated user; GET /deposits lists the
| caller's deposit history and GET /deposits/methods enumerates the available
| methods.
|
*/
Route::prefix('v1')
    ->name('api.v1.wallet.conversions.')
    ->middleware(['auth:sanctum', 'active', 'throttle:api'])
    ->group(function (): void {
        Route::get('/wallet/conversions', [WalletConversionController::class, 'index'])
            ->name('index');
        Route::get('/wallet/conversions/summary', [WalletConversionController::class, 'summary'])
            ->name('summary');
        Route::post('/wallet/conversions/quote', [WalletConversionController::class, 'quote'])
            ->middleware(['adult', 'legal.current', 'conversion.enabled', 'throttle:wallet-conversion-quote'])
            ->name('quote');
        Route::post('/wallet/conversions', [WalletConversionController::class, 'store'])
            ->middleware(['adult', 'legal.current', 'conversion.enabled', 'conversion.idempotency', 'throttle:wallet-conversion-execute'])
            ->name('store');
        Route::get('/wallet/conversions/{reference}', [WalletConversionController::class, 'show'])
            ->where('reference', '[A-Za-z0-9_-]{1,80}')
            ->name('show');
        Route::post('/wallet/conversions/{reference}/reverse', [WalletConversionController::class, 'reverse'])
            ->where('reference', '[A-Za-z0-9_-]{1,80}')
            ->middleware(['adult', 'legal.current', 'conversion.idempotency', 'throttle:wallet-conversion-admin'])
            ->name('reverse');
    });

// Convert & Transfer Center: the transfer JSON API. Same BalanceTransferController as the web player.transfer.* routes,
// mounted like the wallet-conversion API above (auth:sanctum + active + throttle:api) with the web routes' per-route
// middleware. ForceJsonResponse makes `index` answer JSON for any client (that action is content-negotiated); the panel names its
// endpoints with the web routes, so UseApiUrlsInTransferPanel swaps those four URLs for the API ones.
Route::prefix('v1')
    ->name('api.v1.wallet.transfers.')
    ->middleware(['auth:sanctum', 'active', 'throttle:api', \App\Http\Middleware\ForceJsonResponse::class, \App\Http\Middleware\UseApiUrlsInTransferPanel::class])
    ->group(function (): void {
        Route::get('/wallet/transfers/panel', [\App\Http\Controllers\Transfer\BalanceTransferController::class, 'panel'])
            ->name('panel');
        Route::post('/wallet/transfers/quote', [\App\Http\Controllers\Transfer\BalanceTransferController::class, 'quote'])
            ->middleware('throttle:financial-critical')
            ->name('quote');
        Route::post('/wallet/transfers', [\App\Http\Controllers\Transfer\BalanceTransferController::class, 'store'])
            ->middleware(['adult', 'legal.current', 'throttle:financial-critical'])
            ->name('store');
        Route::get('/wallet/transfers', [\App\Http\Controllers\Transfer\BalanceTransferController::class, 'index'])
            ->name('index');
        Route::get('/wallet/transfers/{reference}', [\App\Http\Controllers\Transfer\BalanceTransferController::class, 'show'])
            ->where('reference', '[A-Za-z0-9_-]{1,32}')
            ->name('show');
    });

// Convert & Transfer Center: the member's conversion limits, usage and fees as JSON (the "Limits & Fees" page data). Read-only.
Route::middleware(['auth:sanctum', 'active', 'throttle:api'])
    ->get('/v1/wallet/conversion-limits', [\App\Http\Controllers\Api\V1\WalletLimitsController::class, 'show'])
    ->name('api.v1.wallet.conversion-limits');

Route::prefix('v1/deposits')
    ->name('api.v1.deposits.')
    ->middleware(['auth:sanctum', 'active', 'throttle:api'])
    ->group(function (): void {
        Route::get('/methods', [DepositController::class, 'methods'])->name('methods');
        Route::get('/', [DepositController::class, 'index'])->name('index');
        Route::post('/', [DepositController::class, 'store'])
            ->middleware(['throttle:deposit', 'adult', 'legal.current'])
            ->name('store');
        Route::post('/{deposit}/proof', [DepositController::class, 'submitProof'])
            ->middleware(['throttle:deposit', 'adult', 'legal.current'])
            ->name('proof');
        Route::get('/{deposit}', [DepositController::class, 'show'])->name('show');
    });

/*
|--------------------------------------------------------------------------
| Payment webhooks (added for the payment-gateway surface)
|--------------------------------------------------------------------------
|
| The one public inbound surface: a gateway POSTs a signed notification to
| /api/v1/payments/webhook/{gateway}. Signature verification is the
| controller's first act, so an unsigned request is refused before any
| payload is parsed or any database state is read. The gateway name in the
| URL chooses the driver, which is what keeps every provider's verification
| scheme in one place.
|
*/
/*
|--------------------------------------------------------------------------
| Payment intent surface (batch-12)
|--------------------------------------------------------------------------
|
| Authenticated intent endpoints: the user is the authenticated principal
| and the wallet is DERIVED from that principal (never accepted from the
| body as authority). Every money claim is re-proven by the service under
| a row lock.
|
*/
Route::prefix('v1/payments')
    ->name('api.v1.payments.')
    ->middleware(['auth:sanctum', 'active', 'throttle:api'])
    ->group(function (): void {
        Route::get('/providers', [PaymentController::class, 'providers'])->name('providers');
        Route::get('/methods', [PaymentController::class, 'methods'])->name('methods');
        Route::post('/intents', [PaymentController::class, 'createIntent'])
            ->middleware(['adult', 'legal.current'])
            ->name('intents.create');
        Route::get('/intents/{intent}', [PaymentController::class, 'showIntent'])->name('intents.show');
        Route::post('/intents/{intent}/cancel', [PaymentController::class, 'cancelIntent'])
            ->middleware(['adult', 'legal.current'])
            ->name('intents.cancel');
    });

/*
|--------------------------------------------------------------------------
| Payment webhooks — the one public inbound money surface
|--------------------------------------------------------------------------
|
| MIDDLEWARE ORDER IS THE DESIGN, AND `webhook.signature` WAS MISSING FROM IT.
|
| `webhook.signature` was registered as an alias in bootstrap/app.php and
| applied to NO route — dead security code, which is worse than none, because a
| reviewer who finds it concludes this surface is guarded and stops reading.
| It is attached here now, and it is no longer the signature verifier it once
| pretended to be: it is the DURABLE REPLAY GUARD
| (App\Http\Middleware\VerifyWebhookSignature writes webhook_replay_guards).
|
| The order is deliberate:
|
|   1. throttle:webhook    cheap refusal of a flood before any DB work.
|   2. webhook.signature   durable replay refusal, ONE unique-index insert, and
|                          a timestamp window when the provider's protocol
|                          actually carries a timestamp.
|   3. controller          per-provider cryptographic signature verification,
|                          then persistence, then async application.
|
| Replay is refused at step 2 because it is cheap and unambiguous. Signature
| verification stays at step 3 because each provider signs differently (Stripe
| signs "<timestamp>.<body>"; bKash, Nagad, Crypto and Bank Transfer sign the raw
| body) and duplicating that here would create a second definition of "valid
| signature" that could drift from the first — the exact failure mode behind the
| GLO write-boundary regression.
|
| Replay protection previously existed only as a cache entry keyed on event id.
| With CACHE_STORE=file that is atomic on one machine and meaningless across two,
| so the same signed webhook delivered to two containers was "first seen" on
| both. The guard table makes the database the authority.
|
*/
Route::prefix('v1/payments/webhook')
    ->name('api.v1.payments.webhook.')
    ->middleware(['throttle:webhook', 'webhook.signature'])
    ->group(function (): void {
        Route::post('/{gateway}', [PaymentWebhookController::class, 'handle'])->name('handle');
        // Hardened envelope lane (batch-12): signature verification
        // BEFORE persistence, exactly-once by fingerprint, async apply.
        Route::post('/v2/{gateway}', [PaymentWebhookController::class, 'receive'])->name('receive');
    });

Route::prefix('v1/payments/bank-webhook')
    ->name('api.v1.payments.bank-webhook.')
    ->group(function (): void {
        Route::post('/kbank', [\App\Http\Controllers\Api\V1\Payment\KBankWebhookController::class, 'handle'])
            ->middleware(['throttle:webhook', 'webhook.signature:kbank'])->name('kbank');
        Route::post('/scb', [\App\Http\Controllers\Api\V1\Payment\ScbWebhookController::class, 'handle'])
            ->middleware(['throttle:webhook', 'webhook.signature:scb'])->name('scb');
    });

Route::post('v1/payments/stripe-followups', \App\Http\Controllers\Api\V1\StripeDepositFollowupController::class)
    ->middleware('throttle:webhook')
    ->name('api.v1.payments.stripe-followups');

/*
|--------------------------------------------------------------------------
| Shared ticket bearer view (public)
|--------------------------------------------------------------------------
|
| The one deliberately public read besides login: anyone holding a 256-bit
| share token may view the ticket's coarse summary. Possession of the token
| IS the authorization, so there is no auth middleware; the token constraint
| (43 base64url characters) refuses malformed input before the query builder,
| and dead/revoked/unknown tokens all return the same 404.
|
*/
Route::prefix('v1/tickets/shared')
    ->name('api.v1.tickets.shared.')
    ->middleware(['throttle:api'])
    ->group(function (): void {
        Route::get('/{token}', [TicketVerificationController::class, 'shared'])
            ->where('token', '[A-Za-z0-9_-]{43}')
            ->name('show');
    });

/*
|--------------------------------------------------------------------------
| Withdrawals (added for the withdrawal-disbursement surface)
|--------------------------------------------------------------------------
|
| The player-facing withdrawal endpoints behind the same authenticated stack:
| POST /withdrawals requests a withdrawal (immediately reserving the funds in
| the wallet's locked balance), GET /withdrawals lists the caller's history and
| GET /withdrawals/{id} returns one of the caller's own withdrawals by id,
| uuid or reference number, scoped to the authenticated user.
|
*/
Route::prefix('v1/withdrawals')
    ->name('api.v1.withdrawals.')
    ->middleware(['auth:sanctum', 'active', 'throttle:api'])
    ->group(function (): void {
        Route::get('/', [WithdrawalController::class, 'index'])->name('index');
        Route::post('/', [WithdrawalController::class, 'store'])
            ->middleware(['throttle:withdrawal', 'adult', 'legal.current'])
            ->name('store');
        Route::get('/{withdrawal}', [WithdrawalController::class, 'show'])->name('show');
        Route::post('/{withdrawal}/cancel', [WithdrawalController::class, 'cancel'])
            ->middleware(['adult', 'legal.current'])
            ->name('cancel');
    });

/*
|--------------------------------------------------------------------------
| Payouts (Batch-7 API surface)
|--------------------------------------------------------------------------
|
| Player + operator surface over payout obligations. The PayoutPolicy
| owns admittance per payout; the PayoutResource owns sanitization. The
| cancellation route is a PETITION, never a status mutation — obligations
| are financial-court territory, the most a player may do through HTTP is
| state that they no longer want the obligation discharged.
|
*/
Route::prefix('v1/payouts')
    ->name('api.v1.payouts.')
    ->middleware(['auth:sanctum', 'active', 'throttle:api'])
    ->group(function (): void {
        Route::get('/', [PayoutController::class, 'index'])->name('index');
        Route::get('/{payout}', [PayoutController::class, 'show'])->name('show');
        Route::post('/{payout}/cancel', [PayoutController::class, 'cancel'])
            ->middleware(['adult', 'legal.current'])
            ->name('cancel');
    });

/*
|--------------------------------------------------------------------------
| Prize claims (Batch-7)
|--------------------------------------------------------------------------
|
| Player claim surface: submit a claim against a won bet (owner-scoped,
| idempotent against the (bet, claimant, method) identity the service
| derives), inspect one claim, or page through the caller's claim history.
| All eligibility and duplicate rules live inside PrizeClaimService; the
| endpoints never duplicate them.
|
*/
Route::prefix('v1/prize-claims')
    ->name('api.v1.prize-claims.')
    ->middleware(['auth:sanctum', 'active', 'throttle:api'])
    ->group(function (): void {
        Route::get('/', [PrizeClaimController::class, 'index'])->name('index');
        Route::post('/', [PrizeClaimController::class, 'store'])
            ->middleware(['throttle:withdrawal', 'adult', 'legal.current'])
            ->name('store');
        Route::get('/{bet}', [PrizeClaimController::class, 'show'])->name('show');
    });

/*
|--------------------------------------------------------------------------
| Ticket product catalogue (Batch-7)
|--------------------------------------------------------------------------
|
| Public consumers see ACTIVE products only; operators may widen to the
| full lifecycle with the lane parameter (demoted for everyone else).
|
*/
Route::prefix('v1/ticket-products')
    ->name('api.v1.ticket-products.')
    ->middleware(['auth:sanctum', 'active', 'throttle:api'])
    ->group(function (): void {
        Route::get('/', [TicketProductController::class, 'index'])->name('index');
        Route::get('/{product}', [TicketProductController::class, 'show'])->name('show');
    });

/*
|--------------------------------------------------------------------------
| Identity-bound ticket ownership (Batch-7)
|--------------------------------------------------------------------------
|
| Owner-scoped read side only: the caller's OWN bound tickets and one
| ticket's binding stamp, resolved through the ownership lane itself.
| Bindings/locks/claims mutate elsewhere (purchase lanes, claim lanes,
| operator console) — this surface never moves ownership.
|
*/
Route::prefix('v1/ticket-ownership')
    ->name('api.v1.ticket-ownership.')
    ->middleware(['auth:sanctum', 'active', 'throttle:api'])
    ->group(function (): void {
        Route::get('/', [TicketOwnershipController::class, 'index'])->name('index');
        Route::get('/{ticket}', [TicketOwnershipController::class, 'show'])->name('show');
    });

/*
|--------------------------------------------------------------------------
| Draw results (Batch-7)
|--------------------------------------------------------------------------
|
| The controlled result pipeline surface: public read of a published
| result (operators may read the authorized shape), operator staging
| (MAKER, never publishes), second-pair confirmation (CHECKER), and the
| final publication gesture, which re-derives its numbers from the
| CONFIRMED ingestion card — the HTTP layer can never offer publication
| numbers the checkers never saw.
|
*/
Route::prefix('v1/draws/{draw}/result')
    ->name('api.v1.draws.result.')
    ->middleware(['auth:sanctum', 'active', 'throttle:api'])
    ->group(function (): void {
        Route::get('/', [DrawResultController::class, 'show'])->name('show');
        Route::post('/ingest', [DrawResultController::class, 'storeIngest'])->name('ingest');
        Route::post('/confirm', [DrawResultController::class, 'storeConfirmation'])->name('confirm');
        Route::post('/publish', [DrawResultController::class, 'storePublication'])->name('publish');
    });

/*
|--------------------------------------------------------------------------
| Admin operations (Batch-17)
|--------------------------------------------------------------------------
|
| The admin command surface: evidence-backed operations lifecycle,
| provider operational seats, read-only cross-lane reports with
| checksum-sealed exports, and the audit query view. Admin auth floor
| here matches the desk gate: sanctum + active; capability floors are
| asserted inside the controller (four-eyes lanes are workflow, not
| middleware).
|
*/
Route::prefix('v1/admin')
    ->name('api.v1.admin.')
    ->middleware(['auth:sanctum', 'active', 'throttle:api'])
    ->group(function (): void {
        Route::get('/analytics/dashboard', [LottoFinExecutiveDashboardController::class, 'analyticsApi'])->name('analytics.dashboard');
        Route::get('/reconciliation/live-stream', [LottoFinExecutiveDashboardController::class, 'reconciliationFeedApi'])->name('reconciliation.live-stream');
        Route::post('/operations', [OperationsController::class, 'proposeOperation'])->name('operations.propose');
        Route::get('/operations', [OperationsController::class, 'listOperations'])->name('operations.index');
        Route::get('/operations/{fingerprint}', [OperationsController::class, 'showOperation'])->name('operations.show');
        Route::post('/operations/{fingerprint}/approve', [OperationsController::class, 'approveOperation'])->name('operations.approve');
        Route::put('/providers/{provider}/state', [OperationsController::class, 'seatProviderState'])->name('providers.state');
        Route::get('/providers/health', [OperationsController::class, 'providerHealth'])->name('providers.health');
        Route::post('/reports', [OperationsController::class, 'askReport'])->name('reports.ask');
        Route::get('/reports/{queryFingerprint}/export', [OperationsController::class, 'exportReport'])->name('reports.export');
        Route::get('/audit-logs', [OperationsController::class, 'auditQuery'])->name('audit.query');

        Route::prefix('security')->name('security.')->group(function (): void {
            Route::get('/overview', [SecurityOverviewController::class, 'overview'])->name('overview');
            Route::get('/ip-blocks', [BlockedIpController::class, 'index'])->name('ip-blocks.index');
            Route::post('/ip-blocks', [BlockedIpController::class, 'store'])->name('ip-blocks.store');
            Route::post('/ip-blocks/{id}/unblock', [BlockedIpController::class, 'unblock'])->name('ip-blocks.unblock');
            Route::get('/fraud-alerts', [FraudAlertController::class, 'index'])->name('fraud-alerts.index');
            Route::get('/fraud-alerts/{id}', [FraudAlertController::class, 'show'])->name('fraud-alerts.show');
            Route::post('/fraud-alerts/{id}/review', [FraudAlertController::class, 'review'])->name('fraud-alerts.review');
            Route::get('/malware-scans', [MalwareReviewController::class, 'index'])->name('malware-scans.index');
            Route::post('/malware-scans/{id}/rescan', [MalwareReviewController::class, 'rescan'])->name('malware-scans.rescan');
        });
    });

/*
|--------------------------------------------------------------------------
| Public Legal & Compliance JSON APIs (Terms, Privacy, Fees)
|--------------------------------------------------------------------------
*/
Route::prefix('v1/public/fees')
    ->name('api.v1.public.fees.')
    ->group(function (): void {
        Route::get('/', [PublicLegalFeesController::class, 'getFeesApi'])->name('index');
        Route::post('/calculate', [PublicLegalFeesController::class, 'calculateFeeApi'])->name('calculate');
        Route::get('/search', [PublicLegalFeesController::class, 'searchFeesApi'])->name('search');
        Route::get('/download', [PublicLegalFeesController::class, 'downloadFeesApi'])->name('download');
    });

Route::prefix('v1/public/verification')
    ->name('api.v1.public.verification.')
    ->middleware('throttle:ticket-verification')
    ->group(function (): void {
        Route::get('/guide', [PublicVerificationController::class, 'getGuideApi'])->name('guide');
        Route::post('/check-status', [PublicVerificationController::class, 'checkStatusApi'])->name('status');
        Route::post('/submit-kyc', [PublicVerificationController::class, 'submitKycApi'])->name('submit');
    });

Route::prefix('v1/public/grades')
    ->name('api.v1.public.grades.')
    ->group(function (): void {
        Route::get('/ladder', [PublicGradeController::class, 'getLadderApi'])->name('ladder');
        Route::post('/calculate', [PublicGradeController::class, 'calculateGradeApi'])->name('calculate');
    });

Route::prefix('v1/public/prize-verification')
    ->name('api.v1.public.prize-verification.')
    ->middleware('throttle:ticket-verification')
    ->group(function (): void {
        Route::post('/verify', [PublicPrizeVerificationController::class, 'verifyApi'])->name('verify');
        Route::get('/prize-structure', [PublicPrizeVerificationController::class, 'getPrizeStructureApi'])->name('structure');
    });

Route::prefix('v1/public/lotto-discount')
    ->name('api.v1.public.lotto-discount.')
    ->group(function (): void {
        Route::get('/catalogue', [PublicLottoDiscountController::class, 'getCatalogueApi'])->name('catalogue');
        Route::post('/calculate', [PublicLottoDiscountController::class, 'calculatePayoutApi'])->name('calculate');
    });

Route::prefix('v1/public/how-to-play')
    ->name('api.v1.public.how-to-play.')
    ->group(function (): void {
        Route::get('/rules', [PublicHowToPlayController::class, 'getRulesApi'])->name('rules');
        Route::post('/simulate', [PublicHowToPlayController::class, 'simulateBetTypeApi'])->name('simulate');
    });

Route::prefix('v1/public/faq')
    ->name('api.v1.public.faq.')
    ->group(function (): void {
        Route::get('/list', [PublicFaqController::class, 'getFaqsApi'])->name('list');
        Route::get('/search', [PublicFaqController::class, 'searchFaqsApi'])->name('search');
    });

Route::prefix('v1/public/contact')
    ->name('api.v1.public.contact.')
    ->group(function (): void {
        Route::get('/channels', [PublicContactController::class, 'getChannelsApi'])->name('channels');
        Route::post('/submit', [PublicContactController::class, 'submitTicketApi'])->name('submit');
        Route::post('/status', [PublicContactController::class, 'checkTicketStatusApi'])->name('status');
    });

Route::prefix('v1/public/home')
    ->name('api.v1.public.home.')
    ->group(function (): void {
        Route::get('/', [HomeController::class, 'index'])->name('index');
    });

Route::prefix('v1/public/download')
    ->name('api.v1.public.download.')
    ->group(function (): void {
        Route::get('/builds', [PublicDownloadAppController::class, 'getBuildsApi'])->name('builds');
        Route::post('/verify-checksum', [PublicDownloadAppController::class, 'verifyChecksumApi'])->name('verify-checksum');
        Route::post('/track', [PublicDownloadAppController::class, 'trackDownloadApi'])->name('track');
    });

/*
| Legacy /api/download/* aliases.
|
| The APK checksum and download-telemetry endpoints shipped under
| /api/v1/public/download/* only, while the clients, the SEO integrity suite and
| the public download page's own documentation referenced the shorter
| /api/download/* paths - so those calls answered 404. Both spellings now reach
| the same controller actions with the same throttle, so a client cannot get a
| different answer (or no answer) depending on which path it was built against.
| The alias is POST-only: a GET has no meaning here and 405 is the honest answer.
*/
Route::prefix('download')
    ->name('api.download.')
    ->middleware('throttle:api')
    ->group(function (): void {
        // Compatibility path: same controller evidence, but in the result vocabulary
        // (MATCHED / MISMATCH) that clients built against this shorter URL already read.
        Route::post('/verify-checksum', [PublicDownloadAppController::class, 'verifyChecksumLegacyApi'])->name('verify-checksum');
        Route::post('/track', [PublicDownloadAppController::class, 'trackDownloadApi'])->name('track');
    });

/*
|--------------------------------------------------------------------------
| GLO L6 capability, reservation, transactional purchase and ticket receipt
|--------------------------------------------------------------------------
|
| `api.v1.glo-l6.home` is deliberately NEVER registered: the public `/glo-l6`
| Blade page is served by GloL6HomeService, and a second public JSON home would
| be a second, divergent answer to "what is the current L6 result".
|
| Every mutating route carries the same gates as an ordinary bet: the caller
| must be authenticated, active, adult, have current legal consent and pass the
| fraud gate. `capability` is public because a visitor must be able to learn that
| the lane is NOT CONFIGURED without signing in - and it refuses sales, so an
| unconfigured deployment cannot sell a ticket through this API.
*/
Route::prefix('v1/glo-l6')
    ->name('api.v1.glo-l6.')
    ->group(function (): void {
        Route::get('/capability', [GloL6PurchaseController::class, 'capability'])
            ->middleware('throttle:glo.public')
            ->name('capability');

        Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->group(function (): void {
            Route::post('/reservations', [GloL6PurchaseController::class, 'reserve'])
                ->middleware(['throttle:bet', 'adult', 'legal.current', 'fraud.gate:bet'])
                ->name('reservations.store');

            Route::post('/reservations/{reference}/confirm', [GloL6PurchaseController::class, 'confirm'])
                ->where('reference', '[A-Za-z0-9_\-]{6,64}')
                ->middleware(['throttle:bet', 'adult', 'legal.current', 'fraud.gate:bet'])
                ->name('reservations.confirm');

            Route::delete('/reservations/{reference}', [GloL6PurchaseController::class, 'release'])
                ->where('reference', '[A-Za-z0-9_\-]{6,64}')
                ->middleware('throttle:bet')
                ->name('reservations.release');

            Route::post('/purchases', [GloL6PurchaseController::class, 'purchase'])
                ->middleware(['throttle:bet', 'adult', 'legal.current', 'fraud.gate:bet'])
                ->name('purchases.store');

            Route::get('/tickets', [GloL6PurchaseController::class, 'indexTickets'])
                ->name('tickets.index');

            Route::get('/tickets/{ticketReference}', [GloL6PurchaseController::class, 'showTicket'])
                ->where('ticketReference', '[A-Za-z0-9_\-]{6,64}')
                ->name('tickets.show');
        });
    });

// Legacy deterministic sandbox only. The controller independently refuses real
// money and every environment except local/testing before it reads any payload.
Route::post('/v1/webhooks/deposit/{provider}', [\App\Http\Controllers\Api\V1\DepositWebhookController::class, 'handleWebhook'])
    ->whereIn('provider', ['sandbox'])
    ->middleware('throttle:webhook');
