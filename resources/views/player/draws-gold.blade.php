{{--
 | Draws & Results — the ONE partial your layout includes:   @include('player.draws-gold')
 |
 | It renders one of three pages inside your own layout (header, sidebar and footer stay yours), chosen by $drawsPage:
 |   overview   (default)  the Draws & Results screen              -> player.draws-gold-overview   (/draws, /draws-results)
 |   history               Results History, all four lotteries     -> player.draws-gold-history    (/draws-results/history)
 |   game-draw             one published Speed 88 / Lao-Hanoi draw -> player.draws-gold-game-draw  (/draws-results/games/{game}/{draw})
 |
 | WHY A ROUTER AND NOT MORE VIEWS THAT EXTEND YOUR LAYOUT
 | Your layout's name and sections are yours; guessing them is how a new page ends up with a missing-view 500. The
 | controllers render your existing wrapper (player.draws) and tell this partial which page to draw, so every page
 | sits in exactly the layout the overview does, with no edit to the wrapper.
 |
 | The Vite entries are the same two files for all three pages (CSS and JS detect which page is on screen), so no new
 | Vite input is needed.
 --}}
@php
    $drawsPage = isset($drawsPage) && in_array($drawsPage, ['overview', 'history', 'game-draw'], true) ? $drawsPage : 'overview';
@endphp
@once
    @vite(['resources/css/draws-gold.css', 'resources/js/draws-gold.js'])
@endonce

@include('player.draws-gold-'.$drawsPage)
