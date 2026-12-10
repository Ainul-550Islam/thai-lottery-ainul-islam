<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Submits a member testimonial for moderation.
 *
 * Bounds are identical to the web form (quote 20..280 characters, rating 1..5).
 * Authorship, display name, status and publication are decided server-side, so
 * a client that tries to send them is rejected instead of silently ignored.
 */
final class StoreTestimonialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'quote' => ['required', 'string', 'min:20', 'max:280'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'user_id' => ['prohibited'],
            'display_name' => ['prohibited'],
            'status' => ['prohibited'],
            'published_at' => ['prohibited'],
        ];
    }
}
