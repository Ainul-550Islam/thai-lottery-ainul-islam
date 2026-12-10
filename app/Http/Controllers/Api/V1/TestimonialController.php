<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\StoreTestimonialRequest;
use App\Http\Resources\MemberTestimonialResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\Marketing\SocialProofService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Testimonial submission for the mobile app.
 *
 * A thin shell over SocialProofService, which owns the policy: the
 * self-exclusion block, the prohibited-claims screen and moderation. A
 * submission is always created as "pending"; nothing here publishes anything.
 *
 * A refusal is returned as a stable code with a message authored here, never
 * with the exception's own text: the policy exceptions can name WHY a member
 * is refused (a self-exclusion, for one), which the API's responsible-gaming
 * handler deliberately keeps generic. The reason goes to the log, where
 * operators can read it and members cannot.
 */
final class TestimonialController
{
    public function __construct(
        private readonly SocialProofService $socialProof,
    ) {}

    public function store(StoreTestimonialRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();
        $validated = $request->validated();

        try {
            $testimonial = $this->socialProof->submitTestimonial(
                author: $member,
                rawQuote: (string) $validated['quote'],
                rating: (int) $validated['rating'],
                locale: app()->getLocale(),
            );
        } catch (DomainException $exception) {
            $this->logRefusal($member, 'api.testimonial_refused', $exception);

            return ApiResponse::error('testimonial_not_allowed', 'This testimonial cannot be submitted.', 422);
        } catch (InvalidArgumentException $exception) {
            $this->logRefusal($member, 'api.testimonial_invalid', $exception);

            return ApiResponse::error('testimonial_invalid', 'The testimonial could not be accepted.', 422);
        }

        return ApiResponse::success(
            ['testimonial' => (new MemberTestimonialResource($testimonial))->resolve($request)],
            'Testimonial submitted for review.',
            201,
        );
    }

    private function logRefusal(User $member, string $event, \Throwable $exception): void
    {
        Log::info($event, [
            'user_id' => $member->getKey(),
            'exception' => $exception::class,
            'reason' => $exception->getMessage(),
        ]);
    }
}
