<?php

declare(strict_types=1);

namespace App\Services\Player\TicketCenter;

use DateTimeImmutable;

/**
 * The date-range vocabulary of the My Tickets Center (7d | 30d | 90d | all).
 *
 * It is the same vocabulary the range <select> in layouts/tickets.blade.php offers, and the
 * default (30d) is the value that layout pre-selects, so the data and the label never disagree.
 *
 * WINDOWS ARE ROLLING, NOT CALENDAR-ALIGNED
 * "Last 7 Days" is the 7 x 24 hours ending now. A rolling window has no timezone ambiguity (the
 * server's wall clock and the player's Thailand clock cannot put the same ticket on two sides of a
 * midnight), and the comparison window used for the percentage deltas is exactly as long.
 *
 * Windows are half-open: [from, to). The current window has no upper bound (a ticket cannot be
 * issued in the future); the previous window ends exactly where the current one starts, so a ticket
 * is counted in one window or the other, never both.
 *
 * No framework dependency: this class is unit-testable with plain PHP.
 */
final class TicketCenterRange
{
    public const D7 = '7d';

    public const D30 = '30d';

    public const D90 = '90d';

    public const ALL = 'all';

    public const DEFAULT = self::D30;

    private function __construct(
        public readonly string $key,
        private readonly ?int $days,
    ) {
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return [self::D7, self::D30, self::D90, self::ALL];
    }

    /**
     * An unknown or missing key resolves to the default, never to "all": a typo must not turn into
     * an unbounded query.
     */
    public static function from(?string $key): self
    {
        return match ($key) {
            self::D7 => new self(self::D7, 7),
            self::D90 => new self(self::D90, 90),
            self::ALL => new self(self::ALL, null),
            default => new self(self::D30, 30),
        };
    }

    public function isAll(): bool
    {
        return $this->days === null;
    }

    public function days(): ?int
    {
        return $this->days;
    }

    /**
     * The current window: from = now - N days (inclusive), no upper bound.
     * For "all" both ends are null.
     *
     * @return array{from: ?DateTimeImmutable, to: ?DateTimeImmutable}
     */
    public function window(DateTimeImmutable $now): array
    {
        if ($this->days === null) {
            return ['from' => null, 'to' => null];
        }

        return ['from' => $now->modify('-'.$this->days.' days'), 'to' => null];
    }

    /**
     * The window of equal length immediately before the current one, used only to compute the
     * percentage deltas. "all" has no previous window, so there is nothing to compare against and
     * the deltas are null (never computed against an invented baseline).
     *
     * @return array{from: DateTimeImmutable, to: DateTimeImmutable}|null
     */
    public function previousWindow(DateTimeImmutable $now): ?array
    {
        if ($this->days === null) {
            return null;
        }

        return [
            'from' => $now->modify('-'.($this->days * 2).' days'),
            'to' => $now->modify('-'.$this->days.' days'),
        ];
    }
}
