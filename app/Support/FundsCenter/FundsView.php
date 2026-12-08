<?php

declare(strict_types=1);

namespace App\Support\FundsCenter;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Small, side-effect free helpers used by the Funds Center Blade views.
 *
 * Keeping them here means the 14 views stay short and every page formats money, dates, links and icons
 * the same way (gold-center.js mirrors the same rules for live updates).
 */
final class FundsView
{
    /** Row labels that identify "the thing a player copies" in a payment-details box. */
    private const COPY_LABEL = '/account|number|id|address|wallet|phone|mobile|reference/i';

    /** status key => icon symbol suffix used in the views (fc-ok / fc-wait / fc-x). */
    private const STATUS_ICON = [
        'completed' => 'ok', 'success' => 'ok', 'approved' => 'ok', 'paid' => 'ok',
        'pending' => 'wait', 'processing' => 'wait', 'under_review' => 'wait', 'review' => 'wait',
        'failed' => 'x', 'rejected' => 'x', 'cancelled' => 'x', 'canceled' => 'x', 'expired' => 'x',
    ];

    /** Route url when the route exists, otherwise the fallback (keeps pages renderable while routes are still being added). */
    public static function url(string $name, string $fallback = '#', array $params = []): string
    {
        return Route::has($name) ? route($name, $params) : $fallback;
    }

    /** Only same-site paths, anchors and http(s) urls may end up in an href. */
    public static function safeUrl(?string $url): string
    {
        $url = (string) $url;

        return preg_match('~^(?:/|#|https?://)~i', $url) === 1 ? $url : '#';
    }

    /** Image names are relative to public/images/dw; absolute urls and data uris pass through. */
    public static function icon(?string $value): string
    {
        $value = (string) $value;
        if ($value === '') {
            return '';
        }
        if (preg_match('~^(?:[a-z][a-z0-9+.-]*:)?//~i', $value) === 1 || str_starts_with($value, '/') || str_starts_with($value, 'data:')) {
            return $value;
        }

        return asset('images/dw/' . ltrim($value, '/'));
    }

    /** "฿1,000" / "฿1,000.00" - the symbol comes from the state, nothing is hard-coded. */
    public static function money(mixed $amount, string $symbol = '฿', int $decimals = 0): string
    {
        if (! is_numeric($amount)) {
            return '';
        }

        return $symbol . number_format((float) $amount, $decimals, '.', ',');
    }

    /** "Nov 08, 2025 08:45 PM" in the page time zone. */
    public static function when(?string $iso, string $timezone = 'Asia/Bangkok'): string
    {
        if ($iso === null || $iso === '') {
            return '';
        }
        try {
            return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone($timezone))->format('M d, Y h:i A');
        } catch (Throwable) {
            return '';
        }
    }

    /** ok | wait | x */
    public static function statusIcon(?string $status): string
    {
        return self::STATUS_ICON[strtolower((string) $status)] ?? 'wait';
    }

    /** class-safe token: "Under Review" -> "under_review" is NOT applied, only characters are cleaned. */
    public static function css(?string $value): string
    {
        return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)) ?? '';
    }

    /** "under_review" -> "Under Review" */
    public static function title(?string $value): string
    {
        return ucwords(trim((string) preg_replace('/[_-]+/', ' ', (string) $value)));
    }

    /**
     * The value behind the Copy button of a payment-details block:
     * an explicit "copy" wins, else the first row whose label looks like an account / id / address, else the first row.
     *
     * @param  array{rows?: array<int, array{label?: string, value?: string}>, copy?: string}  $details
     */
    public static function copyValue(array $details): string
    {
        if (isset($details['copy']) && $details['copy'] !== '') {
            return (string) $details['copy'];
        }
        $rows = $details['rows'] ?? [];
        foreach ($rows as $row) {
            if (preg_match(self::COPY_LABEL, (string) ($row['label'] ?? '')) === 1) {
                return (string) ($row['value'] ?? '');
            }
        }

        return (string) ($rows[0]['value'] ?? '');
    }

    /** First item whose "key" equals $key, or the first item, or null. */
    public static function pick(array $items, ?string $key): ?array
    {
        foreach ($items as $item) {
            if (is_array($item) && ($item['key'] ?? null) === $key) {
                return $item;
            }
        }

        return is_array($items[0] ?? null) ? $items[0] : null;
    }
}
