<?php

declare(strict_types=1);

/*
 | Promo card in the sidebar of the gold pages (the "Get 100% Bonus ... Claim Now" card of the design).
 |
 | EMPTY by default: the sidebar then shows its VIP Club card. Add a campaign here ONLY if the platform really honours
 | it: the card is a promise to the player, and this file does not create the bonus, it only announces it.
 |
 | Campaigns are tried in order; the first valid one that is active right now is shown.
 |   'title'      required, at most 60 characters
 |   'subtitle'   optional, at most 80
 |   'cta'        required, button text, at most 30
 |   'route'      required, the NAME of an existing route the button opens (a campaign whose route does not exist is skipped,
 |                so the card never has a dead button)
 |   'starts_at'  optional ISO 8601 instant, inclusive      'ends_at'  optional ISO 8601 instant, exclusive
 */
return [
    'sidebar' => [
        // [
        //     'title' => 'Get 100% Bonus',
        //     'subtitle' => 'on Your First Deposit',
        //     'cta' => 'Claim Now',
        //     'route' => 'player.deposit',
        //     'starts_at' => '2026-12-01T00:00:00+07:00',
        //     'ends_at' => null,
        // ],
    ],
];
