<?php

declare(strict_types=1);

/**
 * EXAMPLE ONLY. It lives in docs/, not config/, so Laravel does not load it.
 *
 * The bet types of the PCSO 6D game, written in the vocabulary the digit-game lane already has
 * (selection_digits, match_mode, payout_multiplier; the match modes are those of App\Enums\GameMatchMode:
 * exact, any_order, prefix, suffix). Every official prize tier of PCSO 6D is one of these:
 *
 *   6 digits in exact order      -> exact_6d
 *   first 5 / 4 / 3 / 2 digits   -> prefix_5d ... prefix_2d
 *   last  5 / 4 / 3 / 2 digits   -> suffix_5d ... suffix_2d
 *
 * so no new matching code is needed: the game is declared with data.
 *
 * MULTIPLIERS: payout_multiplier = 0.9 x 10^digits, i.e. the fair odds (1 in 10^digits) less a 10% house edge.
 * PCSO's own prize ratios (4, 40, 400, 4,000 and 15,000 times) are NOT used: on the real game ONE ticket plays
 * every tier at once, here every tier is a separate bet, so those ratios would return about 4% on each bet.
 * If the house edge of your other games is not 10%, scale all nine by (1 - edge) / 0.9.
 *
 * Put this array under 'pcso_6d' in config/lottery_games.php, beside speed_88, and give it every other key that
 * your speed_88 entry carries (name, stake limits, schedule, official rules and their verification, result
 * source, liability limits). Those are yours to set; see docs/pcso-6d/PCSO_6D_SPEC.md.
 */
return [
    'pcso_6d' => [
        'name' => 'PCSO 6D',
        'bet_types' => [
            'exact_6d' => ['selection_digits' => 6, 'match_mode' => 'exact', 'payout_multiplier' => '900000'],
            'prefix_5d' => ['selection_digits' => 5, 'match_mode' => 'prefix', 'payout_multiplier' => '90000'],
            'suffix_5d' => ['selection_digits' => 5, 'match_mode' => 'suffix', 'payout_multiplier' => '90000'],
            'prefix_4d' => ['selection_digits' => 4, 'match_mode' => 'prefix', 'payout_multiplier' => '9000'],
            'suffix_4d' => ['selection_digits' => 4, 'match_mode' => 'suffix', 'payout_multiplier' => '9000'],
            'prefix_3d' => ['selection_digits' => 3, 'match_mode' => 'prefix', 'payout_multiplier' => '900'],
            'suffix_3d' => ['selection_digits' => 3, 'match_mode' => 'suffix', 'payout_multiplier' => '900'],
            'prefix_2d' => ['selection_digits' => 2, 'match_mode' => 'prefix', 'payout_multiplier' => '90'],
            'suffix_2d' => ['selection_digits' => 2, 'match_mode' => 'suffix', 'payout_multiplier' => '90'],
        ],
    ],
];
