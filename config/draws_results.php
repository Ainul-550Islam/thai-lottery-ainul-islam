<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Draws & Results page - real-data read model
|--------------------------------------------------------------------------
|
| WHAT THIS FILE IS
| Presentation limits and switches for the player "Draws & Results" page
| (resources/views/player/draws-gold.blade.php). It is NOT a rules source and
| it declares NO result, NO draw time and NO prize: every figure the page shows
| is read from the same services that already answer the public result APIs
| (GloPublicResultService, GameResultIngestionService, PcsoLotteryResultService).
|
| WHY THESE ARE CONFIG AND NOT CONSTANTS
| They are display sizes and a cache lifetime - the kind of number an operator
| tunes without a deploy. None of them can change which result is public.
|
*/

return [

    /*
    | Master switch for this lane's routes. false removes the page and both JSON
    | endpoints; nothing else in the application is affected.
    */
    'enabled' => (bool) env('DRAWS_RESULTS_ENABLED', true),

    /*
    | The timezone every date and time on the page is shown in. The existing
    | GLO / PCSO / digit-game lanes all publish in Asia/Bangkok, so this defaults
    | to the application timezone (config/app.php, which defaults to Asia/Bangkok).
    */
    'timezone' => (string) env('DRAWS_RESULTS_TIMEZONE', env('APP_TIMEZONE', 'Asia/Bangkok')),

    /*
    | One cached copy of the whole page state, shared by every player.
    |
    | The state contains only PUBLIC data (published results and the draw
    | schedule), so one copy for everybody is correct and keeps a busy results
    | night from becoming one set of queries per open browser tab.
    |
    | The TTL is deliberately short: a result that was just published must reach
    | the page within seconds. A state in which EVERY lottery failed is never
    | cached, so a transient outage is retried on the next request.
    */
    'cache' => [
        'enabled' => (bool) env('DRAWS_RESULTS_CACHE_ENABLED', true),
        'ttl_seconds' => (int) env('DRAWS_RESULTS_CACHE_TTL', 20),
        'key' => 'draws-results.state.v1',
    ],

    /*
    | How many rows each lottery contributes.
    |
    |   latest_per_lottery   rows in the "Latest Results" panel for one lottery tab
    |   history_per_lottery  rows kept for "Draw Results by Lottery"
    |   scan_rows            newest GLO draws INSPECTED to find that many verified
    |                        ones (a row whose result is not verified is skipped,
    |                        so the scan must be wider than the page)
    |   import_scan_rows     newest digit-game IMPORTS inspected to find that many
    |                        published ones. Wider than scan_rows on purpose: staged,
    |                        rejected, superseded and pruned imports sit between the
    |                        published ones, and a fast game produces many of them
    |   calendar_*           the window of draw days sent for the calendar dots
    |   calendar_max_rows    hard bound on the calendar query (a fast game can
    |                        have many draws a day; the query must not grow with it)
    */
    'limits' => [
        'latest_per_lottery' => 4,
        'history_per_lottery' => 8,
        'scan_rows' => 60,
        'import_scan_rows' => 200,
        'calendar_months_back' => 3,
        'calendar_months_ahead' => 3,
        'calendar_max_rows' => 6000,
    ],

    /*
    | Results History (the page behind "Results History", "View All" and "View Calendar",
    | and its JSON endpoint). Every request is validated against these by HistoryQuery.
    |
    |   per_page / max_per_page  default and ceiling of rows per page
    |   window_days              how far back history can be read. The platform's own GLO
    |                            history is a 2-year window (glo.result_experience.history_years);
    |                            this is the same bound for all four lotteries
    |   max_span_days            the widest from..to a single request may cover
    |   max_page                 the highest page number accepted
    */
    'history' => [
        'per_page' => 20,
        'max_per_page' => 50,
        'window_days' => 730,
        'max_span_days' => 400,
        'max_page' => 5000,
    ],

    /*
    | How often an open page re-reads the state, in seconds. 0 turns polling off.
    | The page also refreshes by itself when a countdown reaches zero and when a
    | hidden tab becomes visible again.
    */
    'poll_seconds' => (int) env('DRAWS_RESULTS_POLL_SECONDS', 30),

    /*
    | Requests per minute, per signed-in player (or per IP), for the JSON
    | endpoints. Polling every 30 seconds costs 2 a minute per open tab.
    */
    'rate_limit_per_minute' => (int) env('DRAWS_RESULTS_RATE_LIMIT', 120),

    /*
    | The four lotteries on the page, in display order. The keys are the keys the
    | page's JavaScript uses (glo | s88 | lao | pcso) and must not be renamed.
    |
    | game_code ties a lottery to config/lottery_games.php (the digit-game lane).
    | glo_first_prize_as_jackpot fills the GLO "Jackpot" column from the official
    | first prize in config('glo.prizes.first.amount'); the other lotteries have
    | no jackpot figure anywhere in the database, so their column shows a dash.
    */
    'lotteries' => [
        'glo' => ['label' => 'GLO L6', 'enabled' => true, 'glo_first_prize_as_jackpot' => true],
        's88' => ['label' => 'Speed 88', 'enabled' => true, 'game_code' => 'speed_88'],
        'lao' => ['label' => 'Lao-Hanoi 4D', 'enabled' => true, 'game_code' => 'lao_hanoi_4d'],
        'pcso' => [
            'label' => 'PCSO 6D',
            'enabled' => true,

            // OPERATOR-DECLARED draw schedule, used ONLY for the "Next Draw" countdown.
            //
            // Empty by default, and that is deliberate: config('pcso_lottery.draw_times')
            // is explicitly not a schedule and the PCSO lane has no source for an
            // upcoming draw. A countdown to a time nobody declared would be a wrong
            // number on a lottery page, so with nothing declared the countdown shows a
            // dash. Declare the real schedule to turn it on, e.g. in .env:
            //
            //   DRAWS_RESULTS_PCSO_DAYS=2,4,6        (ISO weekdays: 1 = Mon ... 7 = Sun)
            //   DRAWS_RESULTS_PCSO_TIMES=21:00       (HH:MM, comma separated for several)
            //   DRAWS_RESULTS_PCSO_TIMEZONE=Asia/Manila   (the zone those times are in)
            //
            // It never decides whether a result is accepted or shown; see PcsoSchedule.
            'schedule' => [
                'timezone' => (string) env('DRAWS_RESULTS_PCSO_TIMEZONE', 'Asia/Manila'),
                'days' => array_values(array_filter(array_map('trim', explode(',', (string) env('DRAWS_RESULTS_PCSO_DAYS', ''))), static fn (string $v): bool => $v !== '')),
                'times' => array_values(array_filter(array_map('trim', explode(',', (string) env('DRAWS_RESULTS_PCSO_TIMES', ''))), static fn (string $v): bool => $v !== '')),
            ],
        ],
    ],
];
