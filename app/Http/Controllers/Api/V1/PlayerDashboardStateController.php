<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Player\Dashboard\PlayerDashboardStateService;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/player/dashboard  (api.v1.player.dashboard)
 *
 * The endpoint dashboard-gold.blade.php names in data-endpoint. The body is the bare dashboard $state the page
 * renders inline (same service, same numbers), plus bettingClosesAt so a refresh can move the countdown target.
 * The caller only ever sees their own data: the user comes from the authenticated request, never from input.
 */
final class PlayerDashboardStateController extends Controller
{
    public function __construct(private readonly PlayerDashboardStateService $dashboard)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $built = $this->dashboard->build($user);
        $closes = $built['bettingClosesAt'];

        return response()
            ->json($built['state'] + [
                'bettingClosesAt' => $closes instanceof DateTimeInterface
                    ? $closes->format(DATE_ATOM)
                    : (is_string($closes) && $closes !== '' ? $closes : null),
            ])
            ->header('Cache-Control', 'no-store, private');
    }
}
