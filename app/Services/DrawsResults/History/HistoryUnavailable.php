<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\History;

use RuntimeException;

/**
 * A lottery's history could not be read. Carries no detail meant for a player: the
 * cause is logged, and the caller answers "temporarily unavailable".
 */
final class HistoryUnavailable extends RuntimeException {}
