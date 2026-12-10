<?php

declare(strict_types=1);

namespace App\Services\Player\Shell;

use DateTimeImmutable;
use Throwable;

/**
 * The promo card in the sidebar, from campaigns the OPERATOR defines (config/promotions.php).
 *
 * No campaign configured, or none active right now, or none whose route exists = null: the sidebar then shows its
 * VIP Club card. A campaign is never invented and a card is never rendered with a dead button.
 *
 * Priority is the order in the list: the first valid, currently active campaign wins. A campaign is valid when it has
 * a title (<= 60 chars), a cta (<= 30 chars) and a `route` that the $url resolver turns into a URL; subtitle (<= 80)
 * is optional. `starts_at` / `ends_at` are optional ISO 8601 instants: the window is [starts_at, ends_at).
 *
 * No framework dependency: this class is unit-testable with plain PHP.
 *
 * @phpstan-type Promo array{title: string, subtitle: string, cta: string, url: string}
 */
final class SidebarPromoResolver
{
    /**
     * @param  callable(string): ?string  $url  route name => URL, or null when the route does not exist
     * @return array{title: string, subtitle: string, cta: string, url: string}|null
     */
    public static function resolve(mixed $items, DateTimeImmutable $now, callable $url): ?array
    {
        if (! is_array($items)) {
            return null;
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $title = self::text($item['title'] ?? null, 60);
            $cta = self::text($item['cta'] ?? null, 30);
            $subtitle = self::text($item['subtitle'] ?? null, 80, optional: true);
            $route = isset($item['route']) && is_string($item['route']) ? trim($item['route']) : '';

            if ($title === null || $cta === null || $subtitle === null || $route === '') {
                continue;
            }

            if (! self::active($item['starts_at'] ?? null, $item['ends_at'] ?? null, $now)) {
                continue;
            }

            $href = $url($route);

            if (! is_string($href) || $href === '') {
                continue;
            }

            return ['title' => $title, 'subtitle' => $subtitle, 'cta' => $cta, 'url' => $href];
        }

        return null;
    }

    private static function text(mixed $v, int $max, bool $optional = false): ?string
    {
        if ($v === null || $v === '') {
            return $optional ? '' : null;
        }

        $v = is_string($v) ? trim($v) : null;

        if ($v === null || $v === '') {
            return $optional && $v === '' ? '' : null;
        }

        return mb_strlen($v) <= $max ? $v : null;
    }

    private static function active(mixed $startsAt, mixed $endsAt, DateTimeImmutable $now): bool
    {
        try {
            if ($startsAt !== null && $startsAt !== '' && $now < new DateTimeImmutable((string) $startsAt)) {
                return false;
            }

            return ! ($endsAt !== null && $endsAt !== '' && $now >= new DateTimeImmutable((string) $endsAt));
        } catch (Throwable) {
            return false; // an unreadable date never switches a campaign on
        }
    }
}
