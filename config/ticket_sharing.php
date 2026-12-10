<?php

declare(strict_types=1);

/*
 | Share links for a player's own tickets ("Share ticket" on the ticket details page) and the public page they open (/s/{token}).
 |
 | What a link shows to anyone who has it: the game, the draw date, the selected numbers and the status label (Valid / Winning /
 | Not Winning / Pending). It never shows who owns the ticket, the price, the prize amount, the ticket id or the QR code.
 | A link stops working when the player stops sharing it or when it expires; a revoked, expired or unknown link looks the same.
 */
return [
    // how long a new link lives (1 to 30 days; the player may ask for a shorter or longer one inside that range)
    'ttl_days' => 7,

    // how many NEW links one player may create in 24 hours (re-sharing a ticket that already has a live link creates nothing)
    'max_new_links_per_day' => 50,
];
