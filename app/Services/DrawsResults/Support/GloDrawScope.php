<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\Support;

use App\Models\Draw;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which rows of `draws` are GLO's.
 *
 * `draws` also holds the Speed 88 and Lao-Hanoi 4D draws, told apart by
 * draws.game_type (the digit-game code). Those have their own tabs, so GLO is every
 * draw whose game_type is empty or is not a declared digit-game code. The overview
 * reader and the history reader both start here, so "what is GLO" is decided once.
 */
final class GloDrawScope
{
    /**
     * @param  list<string>  $gameCodes  the declared digit-game codes (GameRegistry::codes())
     * @return Builder<Draw>
     */
    public static function query(array $gameCodes): Builder
    {
        return Draw::query()->where(static function (Builder $query) use ($gameCodes): void {
            $query->whereNull('game_type')->orWhere('game_type', '');

            if ($gameCodes !== []) {
                $query->orWhereNotIn('game_type', $gameCodes);
            }
        });
    }
}
