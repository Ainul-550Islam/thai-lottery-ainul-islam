<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only an account that owns a live, Active agent record passes.
 *
 * No agent row, a soft-deleted row (excluded by the model's SoftDeletes scope)
 * and any status other than Active are all refused with 403.
 */
final class EnsureActiveAgent
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        $isActiveAgent = Agent::query()
            ->where('user_id', $user->getKey())
            ->where('status', AgentStatus::Active)
            ->exists();

        abort_unless($isActiveAgent, 403);

        return $next($request);
    }
}
