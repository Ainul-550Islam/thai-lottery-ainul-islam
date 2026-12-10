<?php

declare(strict_types=1);

/*
 | VIP programme shown in the header of every gold page ("VIP Gold" and the crown).
 |
 | The OPERATOR defines the levels; the code invents none. While 'levels' is empty NO tier is shown anywhere
 | (the header shows only the player's name) and no query is made.
 |
 | A player's tier is the HIGHEST level whose min_spend their lifetime spend reaches (equal counts). Lifetime spend is
 | the sum of total_amount of the player's CONFIRMED tickets in the site currency (a cancelled ticket was never spent).
 |
 | Each level
 |   'name'       shown in the header, at most 40 characters
 |   'min_spend'  decimal in the site currency, at most 2 places, e.g. '50000' or '50000.00'
 |   'key'        optional machine key (defaults to the name as a slug)
 |
 | A malformed level is ignored (and logged as a warning); it never breaks a page.
 */
return [
    'levels' => [
        // ['name' => 'VIP Silver', 'min_spend' => '10000'],
        // ['name' => 'VIP Gold', 'min_spend' => '50000'],
    ],
];
