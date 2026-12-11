<?php

declare(strict_types=1);

namespace App\Support\PlaceBet;

use Illuminate\Support\Str;
use UnexpectedValueException;

/**
 * The game types (2D, 3D, 3D Special, 4D ...) a game offers. Every game type has its own page.
 *
 * A type's slug is what the page URL carries (/player/bet/speed-88/3d-special).
 *  - While a draw is open it comes from the market key of that draw's market ("two_digit" -> "two-digit").
 *    The key is the same in every language, so a bookmarked URL keeps working when the visitor switches language.
 *  - While no draw is open the page shows the game's display markets and the slug comes from their label.
 *
 * Pure functions over plain arrays; nothing here reads the request or the database.
 */
final class GameTypes
{
    /**
     * @param  array<array-key, array{label: string, digits: int}>  $marketOptions  the open draw's markets keyed by market key, or []
     * @param  list<array{label: string, digits: int}>  $displayMarkets  shown while there are no markets
     * @return non-empty-list<array{slug: string, market: string|null, label: string, digits: int}>
     */
    public static function list(array $marketOptions, array $displayMarkets): array
    {
        $types = [];
        $taken = [];

        foreach ($marketOptions as $key => $market) {
            if (! is_array($market) || ! isset($market['label'], $market['digits'])) {
                throw new UnexpectedValueException(sprintf('Market "%s" needs a label and digits.', (string) $key));
            }

            $types[] = [
                'slug' => self::unique(self::slugOf((string) $key), $taken),
                'market' => (string) $key,
                'label' => (string) $market['label'],
                'digits' => (int) $market['digits'],
            ];
        }

        if ($types === []) {
            foreach ($displayMarkets as $index => $market) {
                if (! is_array($market) || ! isset($market['label'], $market['digits'])) {
                    throw new UnexpectedValueException(sprintf('Display market #%d needs a label and digits.', $index));
                }

                $types[] = [
                    'slug' => self::unique(self::slugOf((string) $market['label']), $taken),
                    'market' => null,
                    'label' => (string) $market['label'],
                    'digits' => (int) $market['digits'],
                ];
            }
        }

        if ($types === []) {
            throw new UnexpectedValueException('A game needs at least one market or display market to have a page.');
        }

        return $types;
    }

    /**
     * The type a page shows: the one with that slug, or the first type when no slug is given.
     * Null when the game has no such type.
     *
     * @param  list<array{slug: string, market: string|null, label: string, digits: int}>  $types
     * @return array{slug: string, market: string|null, label: string, digits: int}|null
     */
    public static function find(array $types, ?string $slug): ?array
    {
        if ($slug === null || $slug === '') {
            return $types[0] ?? null;
        }

        $slug = strtolower($slug);

        foreach ($types as $type) {
            if ($type['slug'] === $slug) {
                return $type;
            }
        }

        return null;
    }

    /**
     * The first type whose numbers have that many digits (the "2-Number", "3-Number" and "4D" tabs), or null.
     *
     * @param  list<array{slug: string, market: string|null, label: string, digits: int}>  $types
     * @return array{slug: string, market: string|null, label: string, digits: int}|null
     */
    public static function forDigits(array $types, int $digits): ?array
    {
        foreach ($types as $type) {
            if ($type['digits'] === $digits) {
                return $type;
            }
        }

        return null;
    }

    private static function slugOf(string $source): string
    {
        $slug = Str::slug($source);

        return $slug === '' ? 'type' : $slug;
    }

    /**
     * @param  array<string, true>  $taken
     */
    private static function unique(string $slug, array &$taken): string
    {
        $candidate = $slug;
        $suffix = 2;

        while (isset($taken[$candidate])) {
            $candidate = $slug.'-'.$suffix;
            $suffix++;
        }

        $taken[$candidate] = true;

        return $candidate;
    }
}
