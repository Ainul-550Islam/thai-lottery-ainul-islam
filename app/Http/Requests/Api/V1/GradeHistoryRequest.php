<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Query parameters of the account-grade history read.
 *
 * limit mirrors the clamp AccountGradeService::history() applies (1..200), so
 * an out-of-range value is a clear 422 here instead of being silently changed
 * further down.
 */
final class GradeHistoryRequest extends FormRequest
{
    private const DEFAULT_LIMIT = 50;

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
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'user_id' => ['prohibited'],
        ];
    }

    public function limit(): int
    {
        $limit = $this->validated('limit');

        return $limit === null ? self::DEFAULT_LIMIT : (int) $limit;
    }
}
