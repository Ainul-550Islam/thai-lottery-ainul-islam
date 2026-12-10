<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\RegisterPushTokenRequest;
use App\Http\Requests\Api\V1\RevokePushTokenRequest;
use App\Http\Resources\PushSubscriptionResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\Notification\PushNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Device push-token registration for the mobile app.
 *
 * Until now the only way to register an FCM token was the session-authenticated
 * web route, which a token client cannot call. This controller is a thin shell
 * over the same PushNotificationService: the token is hashed for lookup, a
 * token that moves to another account on the same device is re-bound to the
 * current member, and the raw token is never echoed back.
 *
 * Revocation is a POST (not a DELETE with a body) on purpose: several mobile
 * HTTP clients, Retrofit's @DELETE among them, cannot send a body on DELETE.
 *
 * A refused token is returned as a stable code with a message authored here,
 * never with the exception's own text, and the token itself is never logged:
 * only its length and the exception class are.
 */
final class PushTokenController
{
    public function __construct(
        private readonly PushNotificationService $push,
    ) {}

    public function store(RegisterPushTokenRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();
        $validated = $request->validated();

        try {
            $subscription = $this->push->registerSubscription(
                user: $member,
                rawToken: (string) $validated['token'],
                platform: (string) $validated['platform'],
                provider: isset($validated['provider']) ? (string) $validated['provider'] : null,
                locale: isset($validated['locale']) ? (string) $validated['locale'] : app()->getLocale(),
            );
        } catch (InvalidArgumentException $exception) {
            Log::info('api.push_token_refused', [
                'user_id' => $member->getKey(),
                'exception' => $exception::class,
                'token_length' => strlen((string) $validated['token']),
            ]);

            return ApiResponse::error('invalid_push_token', 'The push token is not valid.', 422);
        }

        // Registration is an upsert (a known token is refreshed), so 200 rather
        // than 201. push_enabled tells the app whether the platform will
        // actually deliver pushes right now.
        return ApiResponse::success([
            'subscription' => (new PushSubscriptionResource($subscription))->resolve($request),
            'push_enabled' => (bool) config('conversion_tooling.push.enabled', false),
        ], 'Push token registered.');
    }

    public function revoke(RevokePushTokenRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $revoked = $this->push->revokeSubscription($member, (string) $request->validated('token'));

        // Idempotent: revoking a token that is not registered is not an error,
        // the end state the app asked for already holds.
        return ApiResponse::success(
            ['revoked' => $revoked],
            $revoked ? 'Push token revoked.' : 'Push token was not registered for this account.',
        );
    }
}
