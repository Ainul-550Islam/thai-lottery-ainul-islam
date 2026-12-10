<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

use RuntimeException;

/** A player asked for more new share links in 24 hours than config/ticket_sharing.php allows. */
final class TicketShareLimitExceeded extends RuntimeException {}
