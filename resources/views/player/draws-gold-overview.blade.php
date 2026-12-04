{{--
 | Draws & Results — OVERVIEW (gold theme, matches Thai_Lottery_Draws___Results_Dashboard.png).
 |
 | PAGE CONTENT ONLY: no <html>, no sidebar, no top bar, no footer — your existing layout keeps all of those.
 | You still include only   @include('player.draws-gold')   in your layout: that file is a small router that renders
 | this overview (default), the Results History page (drawsPage = history) or a digit-game draw (drawsPage = game-draw).
 |
 | RESPONSIVE (RWD): the layout follows the width of this block itself (CSS container queries), not the
 | window — so it also adapts next to a sidebar. Your layout needs <meta name="viewport" content="width=device-width, initial-scale=1">.
 |   >= 1000px  WIDE    the 1240px "design canvas" (1 design px = 1 px of the screenshot), scaled to the width
 |                      your layout gives it => always looks like the screenshot.
 |   640-999px  TABLET  real fluid grid (video + countdown, latest + calendar, results + quick access).
 |   < 640px    PHONE   one column, unscaled readable text, touch-size buttons, table becomes stacked rows.
 |
 | DATA — REAL, NEVER INVENTED. This file contains no query and no number of its own.
 |   $state          the page state built by App\Services\DrawsResults\DrawsResultsStateService (GLO L6, Speed 88,
 |                   Lao-Hanoi 4D and PCSO 6D — published results only, next draws, draw days, live-stream URL).
 |                   Supplied by PlayerDrawsResultsController (/draws-results) or, wherever this partial is included
 |                   without it, by App\View\Composers\DrawsResultsComposer. Shape: DrawsState in resources/js/draws-gold.js.
 |   $stateEndpoint  JSON endpoint the page re-reads in the background (route player.draws-results.state).
 |   $statePoll      seconds between background reads (0 = off).
 | If $state is missing the page renders honest empty states and loads from the endpoint; it never shows sample data.
 --}}
@php
    $r = fn ($n, $f = '#') => \Illuminate\Support\Facades\Route::has($n) ? route($n) : $f;
    $state = isset($state) && is_array($state) ? $state : null;
    $poll = isset($statePoll) ? max(0, (int) $statePoll) : 0;
    // Results History covers all four lotteries; the public /results page (GLO only) is the fallback if the lane is off.
    $hist = $r('player.draws-results.history', $r('results.index'));
    // "Check My Ticket" is the ticket check form; the player's own bets are the fallback when that public route is not enabled.
    $ticketUrl = $r('ticket-check', $r('player.bets'));
@endphp
<div class="dr-page" id="dr-root" data-state="ready" data-img="{{ asset('images/gd') }}"
     @if (! empty($stateEndpoint)) data-endpoint="{{ $stateEndpoint }}" @endif
     @if ($poll > 0) data-poll="{{ $poll }}" @endif>
    {{-- HEX flags: no "</script>", "&" or quote in the data can ever end this tag or break the attribute context. --}}
    <script type="application/json" id="dr-state">@json($state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>

    {{-- icon sprite (ids are prefixed dr- so they never clash with your own sprite) --}}
    <svg class="dr-sprite" width="0" height="0" aria-hidden="true" focusable="false"><defs>
        <symbol id="dr-i-grid" viewBox="0 0 24 24"><g fill="#171000"><rect x="2" y="2" width="9.4" height="9.4" rx="2.7"/><rect x="12.6" y="2" width="9.4" height="9.4" rx="2.7"/><rect x="2" y="12.6" width="9.4" height="9.4" rx="2.7"/><rect x="12.6" y="12.6" width="9.4" height="9.4" rx="2.7"/></g><g fill="#d9a21c"><circle cx="6.7" cy="6.7" r="1.15"/><circle cx="17.3" cy="6.7" r="1.15"/><circle cx="6.7" cy="17.3" r="1.15"/><circle cx="17.3" cy="17.3" r="1.15"/></g></symbol>
        <symbol id="dr-i-stopwatch" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"><circle cx="12" cy="13.3" r="8"/><path d="M12 5.3V2.6M9.6 2.1h4.8M18.4 7l1.6-1.6M12 8.6v5l3.2 2.1"/></g></symbol>
        <symbol id="dr-i-arrow" viewBox="0 0 24 24"><path d="M4.5 12h14.5M13 5.8 19.2 12 13 18.2" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.3"/></symbol>
        <symbol id="dr-i-chev-l" viewBox="0 0 24 24"><path d="m15 4.5-7.5 7.5L15 19.5" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.6"/></symbol>
        <symbol id="dr-i-chev-r" viewBox="0 0 24 24"><path d="m9 4.5 7.5 7.5L9 19.5" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.6"/></symbol>
        <symbol id="dr-i-pause" viewBox="0 0 24 24"><rect x="4.5" y="4" width="6" height="16" rx="1.2" fill="currentColor"/><rect x="13.5" y="4" width="6" height="16" rx="1.2" fill="currentColor"/></symbol>
        <symbol id="dr-i-volume" viewBox="0 0 24 24"><path d="M3 9.2h3.6L12 4.6v14.8l-5.4-4.6H3z" fill="currentColor"/><path d="M15.2 8.6a4.8 4.8 0 0 1 0 6.8M17.8 6a8.4 8.4 0 0 1 0 12" fill="none" stroke="currentColor" stroke-linecap="round" stroke-width="2"/></symbol>
        <symbol id="dr-i-cog" viewBox="0 0 24 24"><path fill="currentColor" fill-rule="evenodd" d="M10.3 2h3.4l.5 2.5 1.6.7 2.1-1.4 2.4 2.4-1.4 2.1.7 1.6 2.5.5v3.4l-2.5.5-.7 1.6 1.4 2.1-2.4 2.4-2.1-1.4-1.6.7-.5 2.5h-3.4l-.5-2.5-1.6-.7-2.1 1.4-2.4-2.4 1.4-2.1-.7-1.6L2 13.7v-3.4l2.5-.5.7-1.6-1.4-2.1 2.4-2.4 2.1 1.4 1.6-.7zM12 8.4a3.6 3.6 0 1 0 0 7.2 3.6 3.6 0 0 0 0-7.2z"/></symbol>
        <symbol id="dr-i-pip" viewBox="0 0 24 24"><rect x="2.6" y="4.4" width="18.8" height="13" rx="2.2" fill="none" stroke="currentColor" stroke-width="2.2"/><rect x="11.6" y="9.6" width="7.2" height="4.6" rx="1" fill="currentColor"/><path d="M8 21h8" stroke="currentColor" stroke-linecap="round" stroke-width="2.2"/></symbol>
        <symbol id="dr-i-expand" viewBox="0 0 24 24"><path d="M3.5 9V3.5H9M15 3.5h5.5V9M20.5 15v5.5H15M9 20.5H3.5V15" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.6"/></symbol>
        <linearGradient id="dr-g-bolt" x1="0" y1="0" x2="0.35" y2="1"><stop offset="0" stop-color="#fff9a0"/><stop offset=".45" stop-color="#ffe23a"/><stop offset="1" stop-color="#f0a800"/></linearGradient>
        <symbol id="dr-i-bolt" viewBox="0 0 18 25"><path d="M11.4.4 1.2 13.6h5.9L4.6 24.6 16.8 9.9h-6.2z" fill="url(#dr-g-bolt)" stroke="#d98f00" stroke-width=".5" stroke-linejoin="round"/></symbol>
        <symbol id="dr-i-close" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-linecap="round" stroke-width="2.6"/></symbol>
    </defs></svg>

    <p class="dr-err" role="alert">Could not load draw data. Refresh the page.</p>
    <p class="dr-note" role="status">Showing sample (demo) results. They are not official and never appear in production.</p>

    <div class="dr-canvas" id="dr-canvas">

        {{-- ===== Banner ===== --}}
        <section class="dr-card dr-banner" aria-labelledby="dr-title">
            <img class="dr-bbg" src="{{ asset('images/gd/draws-banner-bg.png') }}" alt="">
            <img class="dr-bl" src="{{ asset('images/gd/draws-banner-left.png') }}" alt="">
            <img class="dr-br" src="{{ asset('images/gd/draws-banner-right.png') }}" alt="">
            <div class="dr-bt">
                <h1 id="dr-title">DRAWS &amp; RESULTS</h1>
                <p>Live Draws <i>•</i> Latest Results <i>•</i> Historical Records</p>
            </div>
        </section>

        {{-- the girl in the banner overflows into the tab row (as in the screenshot) --}}
        <img class="dr-pop" src="{{ asset('images/gd/draws-pop.png') }}" alt="">

        {{-- warm haze that sits behind the tab row (banner glow above, card glow below) --}}
        <div class="dr-rowglow" aria-hidden="true"></div>

        {{-- ===== Lottery tabs ===== --}}
        <nav class="dr-tabs" id="dr-tabs" role="tablist" aria-label="Lotteries">
            <button type="button" class="dr-tab on" role="tab" aria-selected="true" data-k="all"><svg class="dr-ic dr-ic-grid"><use href="#dr-i-grid"/></svg>All Lotteries</button>
            <button type="button" class="dr-tab" role="tab" aria-selected="false" data-k="glo"><img src="{{ asset('images/gd/draws-tab-glo.png') }}" alt="">GLO L6</button>
            <button type="button" class="dr-tab" role="tab" aria-selected="false" data-k="s88"><img src="{{ asset('images/gd/draws-tab-s88.png') }}" alt="">Speed 88</button>
            <button type="button" class="dr-tab" role="tab" aria-selected="false" data-k="lao"><img src="{{ asset('images/gd/draws-tab-lao.png') }}" alt="">Lao-Hanoi 4D</button>
            <button type="button" class="dr-tab" role="tab" aria-selected="false" data-k="pcso"><img src="{{ asset('images/gd/draws-tab-pcso.png') }}" alt="">PCSO 6D</button>
            <a class="dr-hist" href="{{ $hist }}" data-hist><svg class="dr-ic dr-ic-clock"><use href="#dr-i-stopwatch"/></svg>Results History<svg class="dr-ic dr-ic-go"><use href="#dr-i-arrow"/></svg></a>
        </nav>

        {{-- ===== Row 3: live video | countdown | latest results ===== --}}
        <section class="dr-card dr-video" id="dr-video" aria-label="Live draw">
            <img class="dr-poster" src="{{ asset('images/gd/draws-live-poster.png') }}" alt="">
            <header class="dr-vh"><span class="dr-livebadge"><i></i>LIVE</span><b id="dr-vt">GLO L6</b><small>Draw</small></header>
            <button type="button" class="dr-play" id="dr-play" aria-label="Play live draw" title="Live stream is not available right now" disabled></button>
            <div class="dr-frame" id="dr-frame" hidden></div>
            <button type="button" class="dr-stop" id="dr-stop" aria-label="Close live stream" hidden><svg class="dr-ic"><use href="#dr-i-close"/></svg>Close</button>
            <div class="dr-vc">
                <i class="dr-prog" aria-hidden="true"><b></b></i>
                <div class="dr-vcl">
                    <button type="button" id="dr-pause" aria-label="Play or pause stream"><svg class="dr-ic"><use href="#dr-i-pause"/></svg></button>
                    <button type="button" tabindex="-1" aria-hidden="true"><svg class="dr-ic"><use href="#dr-i-volume"/></svg></button>
                    <span class="dr-vlive"><i></i>LIVE</span>
                </div>
                <div class="dr-vcr">
                    <button type="button" tabindex="-1" aria-hidden="true" class="dr-hd"><svg class="dr-ic"><use href="#dr-i-cog"/></svg><em>HD</em></button>
                    <button type="button" tabindex="-1" aria-hidden="true"><svg class="dr-ic"><use href="#dr-i-pip"/></svg></button>
                    <button type="button" id="dr-vfs" aria-label="Fullscreen video"><svg class="dr-ic"><use href="#dr-i-expand"/></svg></button>
                </div>
            </div>
        </section>

        <section class="dr-card dr-count" aria-labelledby="dr-hc">
            <img class="dr-cframe" src="{{ asset('images/gd/draws-count-frame.png') }}" alt="">
            <h2 class="dr-h" id="dr-hc"><svg class="dr-ic dr-ic-sw"><use href="#dr-i-stopwatch"/></svg>Next Draw Countdown</h2>
            <div class="dr-cd" id="dr-cd" data-at="" role="timer"><b data-p>00</b><i>:</i><b data-p>00</b><i>:</i><b data-p>00</b></div>
            <div class="dr-cdl"><span>Hours</span><span>Minutes</span><span>Seconds</span></div>
            <div class="dr-nd">
                <div><h3 id="dr-nt">GLO L6 Draw No.</h3><strong id="dr-nno">—</strong><p id="dr-nat"></p></div>
                <img class="dr-ball" id="dr-ball" src="{{ asset('images/gd/draws-glo-ball.png') }}" alt="">
            </div>
        </section>

        <section class="dr-card dr-latest" aria-labelledby="dr-hl">
            <h2 class="dr-h" id="dr-hl"><img src="{{ asset('images/gd/dr-h-trophy.png') }}" alt="">Latest Results<a class="dr-pill" href="{{ $hist }}" data-hist>View All<svg class="dr-ic"><use href="#dr-i-arrow"/></svg></a></h2>
            <ul class="dr-lr" id="dr-lr" aria-live="polite"></ul>
        </section>

        {{-- ===== Row 4: calendar | results by lottery | quick access ===== --}}
        <section class="dr-card dr-cal" aria-labelledby="dr-hcal">
            <h2 class="dr-h" id="dr-hcal"><img src="{{ asset('images/gd/dr-h-cal.png') }}" alt="">Results Calendar<a class="dr-pill dr-pill-g" href="{{ $hist }}" data-hist data-hist-month>View Calendar<svg class="dr-ic"><use href="#dr-i-arrow"/></svg></a></h2>
            <div class="dr-cn">
                <button type="button" data-m="-12" aria-label="Previous year"><svg class="dr-ic"><use href="#dr-i-chev-l"/></svg></button>
                <button type="button" data-m="-1" aria-label="Previous month"><svg class="dr-ic"><use href="#dr-i-chev-l"/></svg></button>
                <b id="dr-cm"></b>
                <button type="button" data-m="1" aria-label="Next month"><svg class="dr-ic"><use href="#dr-i-chev-r"/></svg></button>
                <button type="button" data-m="12" aria-label="Next year"><svg class="dr-ic"><use href="#dr-i-chev-r"/></svg></button>
            </div>
            <div class="dr-wd"><span>Sun</span><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span></div>
            <div class="dr-cg" id="dr-cg"></div>
        </section>

        <section class="dr-card dr-by" aria-labelledby="dr-hby">
            <h2 class="dr-h" id="dr-hby"><img src="{{ asset('images/gd/dr-h-chart.png') }}" alt="">Draw Results by Lottery</h2>
            <div class="dr-sts" id="dr-sts" role="tablist" aria-label="Results by lottery">
                <button type="button" class="dr-st on" role="tab" aria-selected="true" data-k="glo">GLO L6</button>
                <button type="button" class="dr-st" role="tab" aria-selected="false" data-k="s88">Speed 88</button>
                <button type="button" class="dr-st" role="tab" aria-selected="false" data-k="lao">Lao-Hanoi 4D</button>
                <button type="button" class="dr-st" role="tab" aria-selected="false" data-k="pcso">PCSO 6D</button>
            </div>
            <div class="dr-tbl">
                <div class="dr-th"><span>Draw No.</span><span>Date &amp; Time</span><span>Winning Numbers</span><span>Jackpot</span></div>
                <div id="dr-tb"></div>
            </div>
        </section>

        <section class="dr-card dr-qa" aria-labelledby="dr-hqa">
            <h2 class="dr-h" id="dr-hqa"><svg class="dr-ic dr-ic-bolt"><use href="#dr-i-bolt"/></svg>Quick Access</h2>
            <div class="dr-qg">
                <a class="dr-qt" href="{{ $ticketUrl }}"><img src="{{ asset('images/gd/dr-i-ticket.png') }}" alt=""><span>Check<br>My Ticket</span></a>
                <a class="dr-qt" href="{{ $r('prize-verification') }}"><img src="{{ asset('images/gd/dr-i-trophy.png') }}" alt=""><span>Prize<br>Checker</span></a>
                <a class="dr-qt" href="{{ $hist }}" data-hist><img src="{{ asset('images/gd/dr-i-results.png') }}" alt=""><span>Past Results</span></a>
                <a class="dr-qt" href="{{ $r('prize-verification') }}"><img src="{{ asset('images/gd/dr-i-gift.png') }}" alt=""><span>Claim Prize</span></a>
                <a class="dr-qt" href="{{ $r('how-to-play') }}"><img src="{{ asset('images/gd/dr-i-guide.png') }}" alt=""><span>Lottery<br>Guide</span></a>
                <a class="dr-qt" href="{{ $r('support.index') }}"><img src="{{ asset('images/gd/dr-i-support.png') }}" alt=""><span>Live Support</span></a>
            </div>
        </section>

    </div>
</div>
