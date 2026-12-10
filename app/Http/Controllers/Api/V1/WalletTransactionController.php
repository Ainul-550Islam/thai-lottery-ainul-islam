<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Wallet\ShowWalletTransactionRequest;
use App\Http\Resources\FinancialTransactionDetailResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\Wallet\WalletTransactionDetailService;
use Illuminate\Http\JsonResponse;

/**
 * GET /wallet/transactions/{transaction}: one ledger transaction of the
 * authenticated member, with a pointer to the deposit, withdrawal, payout or bet
 * behind it.
 *
 * Read-only. A transaction that does not exist and one that belongs to another
 * member are both a 404, so ids and reference numbers cannot be probed.
 */
final class WalletTransactionController
{
    public function __construct(
        private readonly WalletTransactionDetailService $details,
    ) {}

    public function show(ShowWalletTransactionRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $detail = $this->details->findFor($member, $request->identifier());

        if ($detail === null) {
            return ApiResponse::error('transaction_not_found', 'Transaction not found.', 404);
        }

        return ApiResponse::success([
            'transaction' => (new FinancialTransactionDetailResource($detail['transaction']))
                ->withRelated($detail['related'])
                ->resolve($request),
        ], 'Transaction retrieved successfully.');
    }
}
