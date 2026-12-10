<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\WalletConversionDirection;
use App\Http\Responses\ApiResponse;
use App\Services\Wallet\Conversion\ConversionFeeCalculator;
use App\Services\Wallet\Conversion\ConversionLimitService;
use App\Support\Wallet\ConversionCurrency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The member's conversion limits, how much of them is already used, and the conversion fees: the data behind the
 * Convert & Transfer Center's "Limits & Fees" page, as JSON. Read-only.
 *
 * Nothing is computed here. Every number comes from the services the conversion engine itself enforces with
 * (ConversionLimitService for the ceilings and the rolling-window totals, ConversionFeeCalculator for the fee), scoped to the
 * authenticated member, so what this reports and what a conversion is refused on cannot disagree.
 * Transfer limits (minimum, maximum, fee and remaining allowance per direction) are served by GET api/v1/wallet/transfers/panel.
 */
final class WalletLimitsController
{
    public function __construct(
        private readonly ConversionLimitService $limits,
        private readonly ConversionFeeCalculator $fees,
    ) {
    }

    public function show(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->getKey();
        $currency = ConversionCurrency::httpConfigured($request);   // same resolution (and same 503) as the conversion API
        $limits = $this->limits->limits($currency);

        $directions = [];
        foreach (WalletConversionDirection::cases() as $direction) {
            $fee = $this->fees->breakdownFor($direction, '0.00', $currency->value);
            $directions[] = [
                'direction' => $direction->value,
                'enabled' => (bool) config('conversions.directions.'.$direction->value.'.enabled', true),
                'fee' => [
                    'configured' => $fee->isConfigured,
                    'calculation' => $fee->calculation,
                    'rate' => $fee->rate,
                    'percentage' => $fee->percentage,
                    'basis_points' => $fee->basisPoints,
                    'bearer' => $fee->bearer->value,
                    'rule_key' => $fee->ruleKey,
                    'rule_version' => $fee->ruleVersion,
                    'effective_from' => $fee->effectiveFrom,
                    'effective_to' => $fee->effectiveTo,
                ],
            ];
        }

        return ApiResponse::success(
            data: [
                'currency' => $currency->value,
                'conversion' => [
                    'minimum' => $limits->minimum(),
                    'maximum' => $limits->maximum(),
                    'daily_limit' => $limits->dailyLimit(),
                    'monthly_limit' => $limits->monthlyLimit(),
                    'enforces_daily' => $limits->enforcesDailyLimit(),
                    'enforces_monthly' => $limits->enforcesMonthlyLimit(),
                    'used_today' => $this->limits->dailyTotal($userId, $currency),
                    'used_this_month' => $this->limits->monthlyTotal($userId, $currency),
                    'remaining_today' => $this->limits->remainingDaily($userId, $currency),
                    'window_hours' => ConversionLimitService::DAILY_WINDOW_HOURS,
                    'window_days' => ConversionLimitService::MONTHLY_WINDOW_DAYS,
                    'directions' => $directions,
                ],
            ],
            message: 'Conversion limits retrieved successfully.',
        );
    }
}
