<?php

declare(strict_types=1);

namespace App\Services\PlaceBet;

use App\Http\Support\GameErrorStatus;
use Illuminate\Support\Facades\Lang;

/**
 * What a player is told when the digit-game lane refuses a line of their slip.
 *
 * The lane's own refusals (LotteryGameException) are written for developers and operators: they name game codes,
 * gates and configuration paths. The API returns them as they are, because its callers are developers. A browser
 * player is shown a sentence instead, and only the refusals that tell the player how to fix what THEY entered
 * (a number of the wrong width, a stake outside the bounds) are shown as the lane wrote them.
 *
 * Refusals from the existing purchase pipeline (insufficient balance, a closed draw, a risk rejection) already
 * carry player-facing text and are left untouched, exactly as the GLO L6 slip shows them.
 */
final class PlaceBetRefusalText
{
    /**
     * Lane codes whose message describes the player's own input and is safe to show as written.
     *
     * @var list<string>
     */
    private const SHOWN_AS_WRITTEN = [
        'game_number_invalid',
        'stake_not_positive',
        'stake_below_minimum',
        'stake_above_maximum',
    ];

    /**
     * The sentence for one lane refusal: the lane's own message when it describes the player's input, else the
     * translation `placebet.refusal_<code>`, else the generic "slip refused" text.
     */
    public static function forLaneRefusal(string $code, string $message): string
    {
        if (in_array($code, self::SHOWN_AS_WRITTEN, true) && trim($message) !== '') {
            return $message;
        }

        $key = 'placebet.refusal_'.$code;

        return Lang::has($key) ? (string) trans($key) : (string) trans('player.bet_slip_refused');
    }

    /**
     * A copy of a slip report that is safe to hand to a browser: every line refused by the LANE gets a sentence
     * for a player; the machine `reason_code` stays as it was.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public static function forBrowser(array $report): array
    {
        $laneCodes = GameErrorStatus::codes();

        foreach ($report['items'] as $position => $item) {
            $code = $item['reason_code'] ?? null;

            if ($item['outcome'] !== 'refused' || ! is_string($code) || ! in_array($code, $laneCodes, true)) {
                continue;
            }

            $report['items'][$position]['reason'] = self::forLaneRefusal($code, (string) $item['reason']);
        }

        return $report;
    }
}
