<?php

declare(strict_types=1);

namespace App\Services\Affiliate;

use Closure;
use Illuminate\Http\Request;

/**
 * What the member asked to see on a Referral & Affiliate Center page: chart periods, a username search and a list
 * page. One value object, built by fromRequest(), which never rejects anything: an unknown period, a stale page
 * number or a hostile query string falls back to the defaults, so an old bookmarked link still opens.
 *
 * The owner of the data is never part of the query. The signed-in member alone decides whose referrals are read.
 */
final readonly class ReferralCenterPageQuery
{
    /** Period key => number of days (the referral growth chart). */
    public const PERIODS = ['7d' => 7, '30d' => 30, '90d' => 90];

    /** Period key => number of days, or of months for 12m (the earnings chart). */
    public const EARNINGS_PERIODS = ['7d' => 7, '30d' => 30, '90d' => 90, '12m' => 12];

    public function __construct(
        public string $period = '30d',
        public string $earningsPeriod = '30d',
        public string $search = '',
        public int $page = 1,
        public int $perPage = 10,
        public ?Closure $pageUrl = null,
    ) {}

    public function periodDays(): int
    {
        return self::PERIODS[$this->period] ?? 30;
    }

    /** Days for 7d/30d/90d, months for 12m. */
    public function earningsSpan(): int
    {
        return self::EARNINGS_PERIODS[$this->earningsPeriod] ?? 30;
    }

    /**
     * On the earnings page the single `period` query value selects the earnings period; on every other page it
     * selects the referral-growth period.
     */
    public static function fromRequest(Request $request, bool $earningsPage = false): self
    {
        $allowed = $earningsPage ? self::EARNINGS_PERIODS : self::PERIODS;
        $raw = $request->query('period');
        $period = is_string($raw) && array_key_exists($raw, $allowed) ? $raw : '30d';
        $page = $request->query('page');

        return new self(
            period: $earningsPage ? '30d' : $period,
            earningsPeriod: $earningsPage ? $period : '30d',
            search: self::cleanSearch($request->query('q')),
            page: is_scalar($page) && ctype_digit((string) $page) && (int) $page >= 1 ? min((int) $page, 100000) : 1,
            perPage: max(1, min(50, (int) config('referral_center.per_page', 10))),
            pageUrl: static fn (int $page): string => $request->fullUrlWithQuery(['page' => $page]),
        );
    }

    /** LIKE wildcards are dropped, not escaped: the search is a plain "contains" and nothing more. */
    public static function cleanSearch(mixed $raw): string
    {
        $text = is_string($raw) ? trim(str_replace(['%', '_', '\\'], '', $raw)) : '';

        return mb_substr($text, 0, 64);
    }
}
