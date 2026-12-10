<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\GradeHistoryRequest;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\Account\AccountGradeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Grade history and on-demand recalculation for the mobile app.
 *
 * GET /account/grade and /account/grade/entitlements already exist for tokens;
 * the history list and the manual refresh were web-session only
 * (AccountGradeController). Both go through AccountGradeService, the same
 * service the web page uses, so a snapshot written from the app is
 * indistinguishable from one written from the browser.
 *
 * refresh() persists a snapshot, which is why its route carries the same
 * user-keyed "account-grade" limiter the web route has.
 */
final class AccountGradeHistoryController
{
    public function __construct(
        private readonly AccountGradeService $grades,
    ) {}

    public function index(GradeHistoryRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $history = $this->grades->history($member, $request->limit());

        return ApiResponse::success([
            'history' => $history,
            'count' => count($history),
        ], 'Account grade history retrieved.');
    }

    public function refresh(Request $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        return ApiResponse::success(
            ['grade' => $this->snapshot($this->grades->recalculate($member))],
            'Account grade recalculated.',
        );
    }

    /**
     * Whitelists the recalculated row. The discount fields of this snapshot are
     * left out on purpose: the discount the member actually gets is the one
     * GET /account/grade reports, and two sources of that number would invite
     * the app to show the wrong one.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function snapshot(array $row): array
    {
        $next = $row['next_tier'] ?? null;

        return [
            'grade_key' => (string) ($row['grade_key'] ?? ''),
            'grade_name' => (string) ($row['grade_name'] ?? ''),
            'previous_grade_key' => isset($row['previous_grade_key']) ? (string) $row['previous_grade_key'] : null,
            'qualifying_spend' => (string) ($row['qualifying_spend'] ?? '0.00'),
            'period_days' => (int) ($row['period_days'] ?? 0),
            'period_start' => isset($row['period_start']) ? (string) $row['period_start'] : null,
            'period_end' => isset($row['period_end']) ? (string) $row['period_end'] : null,
            'rule_version' => (string) ($row['rule_version'] ?? ''),
            'next_tier' => is_array($next)
                ? [
                    'key' => (string) ($next['key'] ?? ''),
                    'name' => (string) ($next['name'] ?? ''),
                    'min_spend' => (string) ($next['min_spend'] ?? '0'),
                ]
                : null,
            'calculated_at' => isset($row['calculated_at']) ? (string) $row['calculated_at'] : null,
        ];
    }
}
