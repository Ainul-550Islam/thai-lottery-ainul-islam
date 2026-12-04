{{--
 | Draws & Results — RESULTS HISTORY (all four lotteries). Rendered by player.draws-gold when drawsPage = history.
 |
 | PAGE CONTENT ONLY: your layout keeps the header, sidebar and footer.
 |
 | DATA — REAL, NEVER INVENTED. No query and no number of its own in this file.
 |   $history          the first page, already read by the controller (null = it could not be read; the page then says so
 |                     and tries the JSON endpoint). Shape: HistoryPage::toArray() — lottery, page, perPage, from, to,
 |                     month, total, lastPage, rows[]. A row is a published draw, or `pending` (published, result not
 |                     publicly verified) with no numbers.
 |   $historyQuery     the validated query the page was opened with (bad parameters fall back to defaults, never an error page)
 |   $historyEndpoint  JSON endpoint behind the tabs, month arrows and pager (player.draws-results.history.data)
 |   $historyWindowFrom first day of the readable history window (the month arrows stop there)
 |   $overviewUrl      back to the Draws & Results overview
 | The first page paints from the page itself; everything after goes through the JSON endpoint. The address bar follows
 | the selection (?lottery=&month=&page=) so a reload or a shared link opens the same view.
 --}}
@php
    $r = fn ($n, $f = '#') => \Illuminate\Support\Facades\Route::has($n) ? route($n) : $f;
    $history = isset($history) && is_array($history) ? $history : null;
    $q = isset($historyQuery) && is_array($historyQuery)
        ? $historyQuery
        : ['lottery' => 'glo', 'page' => 1, 'perPage' => 20, 'from' => null, 'to' => null, 'month' => null];
    $endpoint = $historyEndpoint ?? $r('player.draws-results.history.data', '');
    $overview = $overviewUrl ?? $r('player.draws-results', $r('player.draws'));
@endphp

<div class="dr-page dh-page" id="dh-root" data-state="ready" data-img="{{ asset('images/gd') }}"
     data-endpoint="{{ $endpoint }}" data-lottery="{{ $q['lottery'] }}" data-month="{{ $q['month'] }}"
     data-page="{{ $q['page'] }}" data-per-page="{{ $q['perPage'] }}" data-from="{{ $q['from'] }}" data-to="{{ $q['to'] }}"
     data-tz="{{ $timezone ?? 'Asia/Bangkok' }}" data-window-from="{{ $historyWindowFrom ?? '' }}">
    {{-- HEX flags: no "</script>", "&" or quote in the data can ever end this tag or break the attribute context. --}}
    <script type="application/json" id="dh-state">@json($history, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>

    <svg class="dr-sprite" width="0" height="0" aria-hidden="true" focusable="false"><defs>
        <symbol id="dh-i-arrow" viewBox="0 0 24 24"><path d="M4.5 12h14.5M13 5.8 19.2 12 13 18.2" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.3"/></symbol>
        <symbol id="dh-i-chev-l" viewBox="0 0 24 24"><path d="m15 4.5-7.5 7.5L15 19.5" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.6"/></symbol>
        <symbol id="dh-i-chev-r" viewBox="0 0 24 24"><path d="m9 4.5 7.5 7.5L9 19.5" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.6"/></symbol>
    </defs></svg>

    <p class="dr-err" role="alert">Could not load results history. Check your connection and try again.</p>
    <p class="dr-note" role="status">Showing sample (demo) results. They are not official and never appear in production.</p>

    <header class="dh-card dh-head">
        <div class="dh-title">
            <h1>Results History</h1>
            <p>Every published draw &mdash; GLO L6, Speed 88, Lao-Hanoi 4D and PCSO 6D</p>
        </div>
        <a class="dh-pill dh-back" href="{{ $overview }}"><svg class="dr-ic dr-ic-flip"><use href="#dh-i-arrow"/></svg>Draws &amp; Results</a>
    </header>

    <nav class="dh-tabs" id="dh-tabs" role="tablist" aria-label="Lotteries">
        <button type="button" class="dh-tab" role="tab" aria-selected="false" data-k="glo"><img src="{{ asset('images/gd/draws-tab-glo.png') }}" alt="">GLO L6</button>
        <button type="button" class="dh-tab" role="tab" aria-selected="false" data-k="s88"><img src="{{ asset('images/gd/draws-tab-s88.png') }}" alt="">Speed 88</button>
        <button type="button" class="dh-tab" role="tab" aria-selected="false" data-k="lao"><img src="{{ asset('images/gd/draws-tab-lao.png') }}" alt="">Lao-Hanoi 4D</button>
        <button type="button" class="dh-tab" role="tab" aria-selected="false" data-k="pcso"><img src="{{ asset('images/gd/draws-tab-pcso.png') }}" alt="">PCSO 6D</button>
    </nav>

    <section class="dh-card dh-panel" id="dh-panel" aria-labelledby="dh-month" aria-busy="false">
        <div class="dh-bar">
            <div class="dh-months" role="group" aria-label="Month">
                <button type="button" id="dh-prev-m" aria-label="Previous month"><svg class="dr-ic"><use href="#dh-i-chev-l"/></svg></button>
                <b id="dh-month">All dates</b>
                <button type="button" id="dh-next-m" aria-label="Next month"><svg class="dr-ic"><use href="#dh-i-chev-r"/></svg></button>
                <button type="button" class="dh-pill" id="dh-all">All dates</button>
            </div>
            <p class="dh-count" id="dh-count" aria-live="polite"></p>
        </div>

        <table class="dh-table">
            <thead>
                <tr><th scope="col">Draw No.</th><th scope="col">Date &amp; Time</th><th scope="col">Winning Numbers</th><th scope="col">Jackpot</th></tr>
            </thead>
            <tbody id="dh-body"></tbody>
        </table>
        <p class="dh-empty" id="dh-empty" hidden></p>

        <nav class="dh-pager" id="dh-pager" aria-label="Pages">
            <button type="button" id="dh-prev" class="dh-pill"><svg class="dr-ic dr-ic-flip"><use href="#dh-i-arrow"/></svg>Previous</button>
            <span id="dh-pg"></span>
            <button type="button" id="dh-next" class="dh-pill">Next<svg class="dr-ic"><use href="#dh-i-arrow"/></svg></button>
        </nav>
    </section>
</div>
