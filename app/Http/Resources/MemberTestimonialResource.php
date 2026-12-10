<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\MemberTestimonial;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the author of a testimonial sees right after submitting it.
 *
 * Reviewer id and review/publication timestamps are moderation internals and
 * are not exposed.
 *
 * @mixin MemberTestimonial
 */
final class MemberTestimonialResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var MemberTestimonial $testimonial */
        $testimonial = $this->resource;

        return [
            'id' => (int) $testimonial->getKey(),
            'status' => (string) $testimonial->status,
            'rating' => (int) $testimonial->rating,
            'quote' => (string) $testimonial->quote,
            'display_name' => (string) $testimonial->display_name,
            'created_at' => $testimonial->created_at?->toIso8601String(),
        ];
    }
}
