<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\Support;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * The operator-DECLARED draw schedule of PCSO 6D, used only to show a countdown.
 *
 * WHY THIS EXISTS AND WHY IT IS EMPTY BY DEFAULT
 * The PCSO lane has no source for an upcoming draw: config('pcso_lottery.draw_times')
 * is explicitly NOT a schedule ("inventing that list would mean rejecting a real draw
 * the operator scheduled differently"), and a draw row only appears once a result is
 * imported. Without a schedule the page can show nothing but a dash for the next PCSO
 * draw. This class lets the OPERATOR say when the draws are (days of the week and
 * local times, in the draw's own timezone) so the countdown can work - and when they
 * say nothing, it answers null and the page keeps showing a dash. A wrong countdown
 * on a lottery page is a worse failure than a missing one, so nothing is assumed.
 *
 * IT IS DISPLAY ONLY
 * It never decides whether a result is accepted, published or visible. A draw that
 * happens at a time that is not declared here is shown like any other as soon as its
 * result is published.
 *
 * Days are ISO weekdays (1 = Monday ... 7 = Sunday), times are 'HH:MM' wall-clock in
 * `timezone`. Anything malformed is dropped (and an empty result means "no
 * schedule"), so a typo in an env file cannot produce a nonsense draw time.
 */
final class PcsoSchedule
{
    /**
     * @param  list<int>  $days
     * @param  list<string>  $times
     */
    private function __construct(
        private readonly array $days,
        private readonly array $times,
        private readonly string $timezone,
    ) {}

    /**
     * @param  array<string, mixed>  $config  ['timezone' => string, 'days' => list<int|string>, 'times' => list<string>]
     */
    public static function fromConfig(array $config): self
    {
        $days = [];

        foreach ((array) ($config['days'] ?? []) as $day) {
            $day = is_int($day) ? $day : (is_string($day) && preg_match('/^\d$/', trim($day)) === 1 ? (int) trim($day) : 0);

            if ($day >= 1 && $day <= 7) {
                $days[$day] = $day;
            }
        }

        $times = [];

        foreach ((array) ($config['times'] ?? []) as $time) {
            $time = is_string($time) ? trim($time) : '';

            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1) {
                $times[$time] = $time;
            }
        }

        $zone = is_string($config['timezone'] ?? null) ? trim((string) $config['timezone']) : '';

        try {
            new DateTimeZone($zone);
        } catch (Throwable) {
            $zone = '';
        }

        ksort($days);
        ksort($times);

        // Without a valid zone there is no way to say WHEN a local time is, so the
        // schedule is treated as not declared rather than guessed to be UTC.
        return $zone === '' ? new self([], [], 'UTC') : new self(array_values($days), array_values($times), $zone);
    }

    public function isDeclared(): bool
    {
        return $this->days !== [] && $this->times !== [];
    }

    /**
     * The first declared draw strictly after $now, or null when nothing is declared.
     */
    public function next(DateTimeImmutable $now): ?DateTimeImmutable
    {
        if (! $this->isDeclared()) {
            return null;
        }

        $zone = new DateTimeZone($this->timezone);
        $local = $now->setTimezone($zone);

        // A declared weekday is at most 7 days away; one extra day covers "today,
        // but every declared time has already passed".
        for ($offset = 0; $offset <= 8; $offset++) {
            $day = $local->setTime(0, 0)->modify('+'.$offset.' days');

            if (! in_array((int) $day->format('N'), $this->days, true)) {
                continue;
            }

            foreach ($this->times as $time) {
                [$hour, $minute] = array_map('intval', explode(':', $time));
                $candidate = $day->setTime($hour, $minute);

                if ($candidate > $local) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
