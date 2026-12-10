<?php

declare(strict_types=1);

namespace App\Services\Player\Shell;

use DateTimeImmutable;
use Illuminate\Support\Facades\Route;

/**
 * Data every gold page shell hands to layouts/gold.blade.php. Nothing here is invented: each value is read from
 * operator configuration and is null when there is nothing real to show.
 */
final class ShellViewData
{
    /**
     * The sidebar promo card for this moment (config/promotions.php), or null: the sidebar then shows its VIP Club card.
     *
     * @return array{title: string, subtitle: string, cta: string, url: string}|null
     */
    public static function promo(): ?array
    {
        return SidebarPromoResolver::resolve(
            config('promotions.sidebar', []),
            new DateTimeImmutable(),
            static fn (string $name): ?string => Route::has($name) ? route($name) : null,
        );
    }
}
