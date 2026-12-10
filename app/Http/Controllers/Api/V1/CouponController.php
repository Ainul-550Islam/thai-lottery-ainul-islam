<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\FinancialException;
use App\Http\Requests\Api\V1\RedeemCouponRequest;
use App\Http\Resources\PromoCouponRedemptionResource;
use App\Http\Responses\ApiResponse;
use App\Models\PromoCouponRedemption;
use App\Models\User;
use App\Services\Compliance\RealMoneyGate;
use App\Services\Promotions\CouponRedemptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Promo-coupon redemption and redemption history for the mobile app.
 *
 * Redemption credits a wallet, so it is a money entry point and this controller
 * treats it like one:
 *
 *  1. It asks the real-money master switch first (RealMoneyGate, fail-closed),
 *     exactly as POST /me/cashback/claim does. The switch must come before the
 *     lookup because a coupon can target the PRIMARY wallet (target_wallet_type =
 *     "primary"), i.e. real, withdrawable money, and the lookup is what must not
 *     run on a deployment that may not move real money. A closed switch is
 *     refused as 503 "real_money_disabled" by the API's own error mapper and
 *     nothing is credited. (The web route reaches CouponRedemptionService
 *     directly and does not ask the switch; closing that is a one-line change in
 *     the service, see MERGE-NOTES.md.)
 *  2. It hands the raw code to CouponRedemptionService, which owns the
 *     self-exclusion block, code normalisation, validity window, usage limits
 *     and the ledger write.
 *  3. It never returns an exception's own text. The coupon domain's refusals are
 *     a closed list of stable codes (the ones CouponRedemptionService throws),
 *     each answered with a message authored in this file; the app localises by
 *     `code`. Self-exclusion keeps the API's responsible-gaming wording. Any other
 *     failure (the real-money switch, a ledger or wallet error) is rethrown to the
 *     API exception handler, which builds its body from a fixed vocabulary and
 *     never forwards a message it did not author (see bootstrap/app.php).
 */
final class CouponController
{
    /**
     * Every refusal CouponRedemptionService throws as a FinancialException,
     * by its stable code: code => [HTTP status, message authored here].
     *
     * @var array<string, array{0: int, 1: string}>
     */
    private const REFUSALS = [
        'coupons_disabled' => [422, 'Promotional codes are currently unavailable.'],
        'invalid_coupon_format' => [422, 'Enter a valid promotional code.'],
        'coupon_not_found' => [404, 'Coupon not found.'],
        'coupon_inactive' => [422, 'This coupon is not active.'],
        'coupon_not_started' => [422, 'This coupon is not active yet.'],
        'coupon_expired' => [422, 'This coupon has expired.'],
        'coupon_exhausted' => [422, 'This coupon has no redemptions left.'],
        'coupon_already_redeemed' => [422, 'This coupon has already been used on this account.'],
        'coupon_minimum_deposit_unmet' => [422, 'A qualifying deposit is required for this coupon.'],
        'first_deposit_bonus_already_claimed' => [422, 'A welcome deposit promotion has already been claimed on this account.'],
        'coupon_zero_grant' => [422, 'This coupon cannot be redeemed.'],
        'coupon_exceeds_ceiling' => [422, 'This coupon cannot be redeemed.'],
        // The code says what happened, the sentence does not: the API's
        // responsible-gaming handler uses this exact wording (bootstrap/app.php).
        'self_excluded_promotional_block' => [422, 'Responsible gaming policy refused the requested operation.'],
    ];

    public function __construct(
        private readonly CouponRedemptionService $coupons,
        private readonly RealMoneyGate $gate,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();
        $perPage = max(1, min(50, $request->integer('per_page', 20)));

        $paginator = PromoCouponRedemption::query()
            ->where('user_id', $member->getKey())
            ->with('coupon')
            ->orderByDesc('id')
            ->paginate($perPage);

        $items = [];
        foreach ($paginator->items() as $redemption) {
            $items[] = (new PromoCouponRedemptionResource($redemption))->resolve($request);
        }

        return ApiResponse::success([
            'items' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ], 'Coupon redemptions retrieved.');
    }

    public function redeem(RedeemCouponRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        try {
            // Fail closed before anything else can run: no lookup, no ledger.
            $this->gate->assertOpen('coupon_redemption');

            $redemption = $this->coupons->redeem($member, $request->code(), $request->ip());
        } catch (FinancialException $exception) {
            $code = (string) ($exception->errorCode() ?? '');
            $refusal = self::REFUSALS[$code] ?? null;

            // Not one of the coupon domain's own refusals (the real-money
            // switch, a ledger or wallet failure): the API exception handler
            // owns that body and its fixed vocabulary.
            if ($refusal === null) {
                throw $exception;
            }

            [$status, $message] = $refusal;

            return ApiResponse::error($code, $message, $status, $this->detailsFor($exception, $code));
        }

        return ApiResponse::success(
            ['redemption' => (new PromoCouponRedemptionResource($redemption->loadMissing('coupon')))->resolve($request)],
            'Coupon redeemed successfully.',
            201,
        );
    }

    /**
     * The one refusal whose context helps the member: how much deposit is
     * needed. Both values are decimal text and a currency code, never raw
     * exception state.
     *
     * @return array<string, string>
     */
    private function detailsFor(FinancialException $exception, string $code): array
    {
        if ($code !== 'coupon_minimum_deposit_unmet') {
            return [];
        }

        return [
            'required' => (string) $exception->contextValue('required'),
            'currency' => (string) $exception->contextValue('currency'),
        ];
    }
}
