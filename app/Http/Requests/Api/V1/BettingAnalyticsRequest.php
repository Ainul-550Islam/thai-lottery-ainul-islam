<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Enums\Currency;
use App\Support\Analytics\BettingSeriesAggregator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Query parameters of GET /me/analytics/betting.
 *
 * All four are optional:
 *   to        Y-m-d, defaults to today (application timezone)
 *   from      Y-m-d, defaults to 29 days before "to" (a 30 day window)
 *   interval  day | week | month, defaults to day
 *   currency  defaults to the platform currency
 *
 * The range is capped at 366 days. That cap is what keeps the endpoint cheap:
 * the service reads the member's bets in the window and buckets them in PHP.
 */
final class BettingAnalyticsRequest extends FormRequest
{
    private const MAX_RANGE_DAYS = 366;

    private const DEFAULT_RANGE_DAYS = 30;

    private const SECONDS_PER_DAY = 86400;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $currency = $this->input('currency');

        if (is_string($currency)) {
            $this->merge(['currency' => strtoupper(trim($currency))]);
        }

        $interval = $this->input('interval');

        if (is_string($interval)) {
            $this->merge(['interval' => strtolower(trim($interval))]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $to = ['nullable', 'date_format:Y-m-d'];

        // after_or_equal:from reads "from" as a date literal when the field is
        // absent and then fails, so the comparison only applies when from is sent.
        if ($this->filled('from')) {
            $to[] = 'after_or_equal:from';
        }

        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => $to,
            'interval' => ['nullable', 'string', Rule::in(BettingSeriesAggregator::intervals())],
            'currency' => ['nullable', 'string', Rule::enum(Currency::class)],
            'user_id' => ['prohibited'],
            'wallet_id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $from = $this->fromDate();
            $to = $this->toDate();

            if ($from > $to) {
                $validator->errors()->add('from', 'The from date must not be after the to date.');

                return;
            }

            if (intdiv($to->getTimestamp() - $from->getTimestamp(), self::SECONDS_PER_DAY) >= self::MAX_RANGE_DAYS) {
                $validator->errors()->add('to', sprintf('The date range may not exceed %d days.', self::MAX_RANGE_DAYS));
            }
        });
    }

    public function toDate(): CarbonImmutable
    {
        $value = $this->input('to');

        return is_string($value) && $value !== ''
            ? CarbonImmutable::parse($value, $this->timezone())->startOfDay()
            : CarbonImmutable::now($this->timezone())->startOfDay();
    }

    public function fromDate(): CarbonImmutable
    {
        $value = $this->input('from');

        return is_string($value) && $value !== ''
            ? CarbonImmutable::parse($value, $this->timezone())->startOfDay()
            : $this->toDate()->subDays(self::DEFAULT_RANGE_DAYS - 1);
    }

    public function seriesInterval(): string
    {
        $interval = $this->input('interval');

        return is_string($interval) && $interval !== '' ? $interval : BettingSeriesAggregator::INTERVAL_DAY;
    }

    public function currency(): Currency
    {
        $value = $this->input('currency');

        if (is_string($value) && $value !== '') {
            $requested = Currency::tryFrom($value);

            if ($requested !== null) {
                return $requested;
            }
        }

        return Currency::tryFrom(strtoupper((string) config('rewards.currency', 'THB'))) ?? Currency::THB;
    }

    private function timezone(): string
    {
        return (string) (config('app.timezone') ?: 'UTC');
    }
}
