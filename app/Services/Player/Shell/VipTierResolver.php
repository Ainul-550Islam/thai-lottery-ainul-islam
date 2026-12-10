<?php

declare(strict_types=1);

namespace App\Services\Player\Shell;

/**
 * Which VIP tier a player is in, from levels the OPERATOR defines (config/vip.php) and the player's real lifetime spend.
 *
 * No levels configured = no VIP programme = null: the header then shows no tier at all. Nothing is invented and there is
 * no default level. A malformed level is skipped (it never breaks a page); normalise() shows what survived.
 *
 * Amounts are decimal strings compared with bcmath at 2 decimals (no float). The player's tier is the HIGHEST level whose
 * min_spend the spend reaches (equal to it counts); two levels with the same min_spend: the one listed later wins.
 *
 * No framework dependency: this class is unit-testable with plain PHP.
 */
final class VipTierResolver
{
    /**
     * @return list<array{key: string, name: string, minSpend: string}> ascending by minSpend
     */
    public static function normalise(mixed $levels): array
    {
        if (! is_array($levels)) {
            return [];
        }

        $clean = [];
        $i = 0;

        foreach ($levels as $level) {
            $i++;

            if (! is_array($level)) {
                continue;
            }

            $name = isset($level['name']) && is_string($level['name']) ? trim($level['name']) : '';
            $min = self::decimal($level['min_spend'] ?? null);

            if ($name === '' || mb_strlen($name) > 40 || $min === null) {
                continue;
            }

            $key = isset($level['key']) && is_string($level['key']) && trim($level['key']) !== ''
                ? trim($level['key'])
                : strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-'));

            $clean[] = ['key' => $key, 'name' => $name, 'minSpend' => $min, 'i' => $i];
        }

        usort($clean, static fn (array $a, array $b): int => bccomp($a['minSpend'], $b['minSpend'], 2) ?: $a['i'] <=> $b['i']);

        return array_map(static fn (array $l): array => ['key' => $l['key'], 'name' => $l['name'], 'minSpend' => $l['minSpend']], $clean);
    }

    /**
     * @param  mixed  $spend  lifetime spend: a decimal string as the database returns it (any number of places up to 8), or a number
     * @return array{key: string, name: string, minSpend: string}|null
     */
    public static function resolve(mixed $levels, mixed $spend): ?array
    {
        $spend = self::amount($spend);
        $tier = null;

        foreach (self::normalise($levels) as $level) {
            if (bccomp($spend, $level['minSpend'], 8) >= 0) {
                $tier = $level;
            }
        }

        return $tier;
    }

    /** The spend as an exact decimal string; anything unreadable (or negative) counts as 0. */
    private static function amount(mixed $v): string
    {
        if (is_int($v) || is_float($v)) {
            $v = number_format((float) $v, 2, '.', '');
        }

        $v = is_string($v) ? trim($v) : '';

        return preg_match('/^\d{1,15}(\.\d{1,8})?$/', $v) === 1 ? $v : '0';
    }

    /** A non-negative decimal with at most 2 places, as a normalised string; null when it is not one. */
    public static function decimal(mixed $v): ?string
    {
        if (is_int($v) || is_float($v)) {
            $v = number_format((float) $v, 2, '.', '');
        }

        if (! is_string($v) || preg_match('/^\d{1,12}(\.\d{1,2})?$/', trim($v)) !== 1) {
            return null;
        }

        return bcadd(trim($v), '0', 2);
    }
}
