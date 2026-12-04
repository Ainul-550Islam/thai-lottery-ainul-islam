{{--
 | Draws & Results — ONE PUBLISHED DIGIT-GAME DRAW (Speed 88 / Lao-Hanoi 4D). Rendered by player.draws-gold when
 | drawsPage = game-draw. PAGE CONTENT ONLY: your layout keeps the header, sidebar and footer.
 |
 | DATA — REAL, NEVER INVENTED. $detail comes from App\Services\DrawsResults\GameDrawDetailService, which answers only for a
 | draw whose result is PUBLISHED (the controller 404s otherwise). Shape: lottery, label, drawNo, at, date, balls[], sample,
 | publishedAt, previous, next. This page is server-rendered: it needs no JavaScript.
 --}}
@php
    $r = fn ($n, $f = '#') => \Illuminate\Support\Facades\Route::has($n) ? route($n) : $f;
    $d = isset($detail) && is_array($detail) ? $detail : [];
    $tz = (string) config('draws_results.timezone', 'Asia/Bangkok');
    $when = function (?string $iso, string $format) use ($tz): string {
        if ($iso === null || $iso === '') {
            return '—';
        }
        try {
            return \Carbon\CarbonImmutable::parse($iso)->setTimezone($tz)->format($format);
        } catch (\Throwable) {
            return '—';
        }
    };
    $overview = $overviewUrl ?? $r('player.draws-results', $r('player.draws'));
    $historyHref = $historyUrl ?? $r('player.draws-results.history', $overview);
    $lot = in_array($d['lottery'] ?? '', ['s88', 'lao'], true) ? $d['lottery'] : 's88';
@endphp

<div class="dr-page dh-page dg-page" id="dg-root" data-img="{{ asset('images/gd') }}" data-lot="{{ $lot }}">
    <svg class="dr-sprite" width="0" height="0" aria-hidden="true" focusable="false"><defs>
        <symbol id="dh-i-arrow" viewBox="0 0 24 24"><path d="M4.5 12h14.5M13 5.8 19.2 12 13 18.2" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.3"/></symbol>
    </defs></svg>

    @if (! empty($d['sample']))
        <p class="dr-note is-on" role="status">This is a sample (demo) result. It is not official and never appears in production.</p>
    @endif

    <header class="dh-card dh-head">
        <div class="dh-title">
            <h1>{{ $d['label'] ?? 'Draw' }} <small>Draw</small></h1>
            <p>{{ $d['drawNo'] ?? '' }}</p>
        </div>
        <a class="dh-pill dh-back" href="{{ $historyHref }}"><svg class="dr-ic dr-ic-flip"><use href="#dh-i-arrow"/></svg>Results History</a>
    </header>

    <section class="dh-card dg-card" aria-labelledby="dg-result">
        <img class="dg-logo" src="{{ asset('images/gd/draws-row-'.$lot.'.png') }}" alt="">

        <div class="dg-main">
            <h2 id="dg-result">Winning Numbers</h2>
            <div class="dg-balls" role="img" aria-label="Winning numbers {{ implode(' ', $d['balls'] ?? []) }}">
                @foreach (($d['balls'] ?? []) as $digit)
                    <i class="dg-ball">{{ $digit }}</i>
                @endforeach
            </div>
        </div>

        <dl class="dg-meta">
            <div><dt>Draw No.</dt><dd>{{ $d['drawNo'] ?? '—' }}</dd></div>
            <div><dt>Draw time</dt><dd>{{ $when($d['at'] ?? null, 'D, M d, Y · H:i') }}</dd></div>
            <div><dt>Result published</dt><dd>{{ $when($d['publishedAt'] ?? null, 'D, M d, Y · H:i') }}</dd></div>
            <div><dt>Time zone</dt><dd>{{ $tz }}</dd></div>
        </dl>

        <nav class="dg-nav" aria-label="Neighbouring draws">
            @if (! empty($d['previous']['url']))
                <a class="dh-pill" href="{{ $d['previous']['url'] }}"><svg class="dr-ic dr-ic-flip"><use href="#dh-i-arrow"/></svg>Previous draw<small>{{ $when($d['previous']['at'] ?? null, 'M d · H:i') }}</small></a>
            @else
                <span></span>
            @endif
            @if (! empty($d['next']['url']))
                <a class="dh-pill" href="{{ $d['next']['url'] }}">Next draw<small>{{ $when($d['next']['at'] ?? null, 'M d · H:i') }}</small><svg class="dr-ic"><use href="#dh-i-arrow"/></svg></a>
            @else
                <span></span>
            @endif
        </nav>
    </section>
</div>
