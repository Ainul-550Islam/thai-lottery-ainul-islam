# Opening Speed 88, Lao-Hanoi 4D and PCSO 6D

Your own rules (batch-2 rule 0.3) forbid inventing official rules, and `config/lottery_games.php` says so on its first page: a guessed multiplier is a silent liability, a guessed draw time is a silent missed draw. So these games open in two steps: a reference rule set you can use today to test, and the official values that only you can supply for real money.

## A. Use all three today (not production)

1. `.env`: `LOTTERY_GAMES_ENABLED=true` and `LOTTERY_GAMES_PROFILE=uat`
2. `php artisan db:seed --class=LotteryGamesSeeder` registers `speed_88`, `lao_hanoi_4d` and `pcso_6d` as unverified and disabled.
3. `php artisan lottery-games:validate-rules` reports no missing value for any of the three.
4. In the admin, run the permission-gated verify action and the enable action for each game. The profile can never mark a game verified by itself.
5. `php artisan lottery-games:generate-draws` creates the upcoming draws. Each game page then shows its draw and takes bets.

`LOTTERY_GAMES_PROFILE` is refused when `APP_ENV=production`; its numbers are reference arithmetic (every bet type at RTP 0.90, under the 0.98 ceiling), not the rules of any game.

## B. Production: the values only you can supply

`php artisan lottery-games:rules:worksheet --write=rules.json` lists what is still open and writes a fill-in skeleton. Today that is 25 values for Speed 88, 25 for Lao-Hanoi 4D and 24 for PCSO 6D:

| Value | Where it comes from |
|---|---|
| digits, timezone, draw_cron | the game's official rules or your licensed result provider |
| cutoff_seconds | your decision: how long before the draw betting stops |
| payout_multiplier per bet type | the official rules, or your own pricing for a house game; the analyzer refuses any bet type at or above RTP 0.98 |
| min_stake, max_stake | your decision |
| max_liability_per_draw, max_liability_per_number | your risk decision |
| settlement_market_key, publication_bridge | a mapping decision; bridge words: `digits`, `digits_left_padded`, `digits_right_padded`, `first:N`, `last:N` |
| result_source (base_url, paths, field names, schema_version) | the API description of your licensed result provider |
| rules_status | stays `unverified`; a person verifies it in the admin, which stamps the checksum |

Then:

1. `php artisan lottery-games:rules:import rules.json --dry-run`, then the same without `--dry-run`.
2. `php artisan lottery-games:validate-rules` must exit 0.
3. Verify and enable each game in the admin. Production has no `LOTTERY_GAMES_PROFILE`.
4. `LOTTERY_GAMES_ENABLED=true`, then `php artisan lottery-games:generate-draws`.

## Already filled in

PCSO 6D draws on Tuesday, Thursday and Saturday at 9:00 PM Manila time, so `draw_cron` is `0 21 * * 2,4,6`. Source: PCSO's own 6D page (pcso-gov.ph/Games/Lotto/6D.html), checked 2026-12-10. Everything else about the three games is still `REQUIRED_INPUT`.
