<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Schedules the encrypted database backup.
 *
 * `backup:execute-encrypted-worm` is the only thing that produces the archive and
 * the `latest.json` pointer that `ops:health` and the production preflight read;
 * without a schedule entry it exists but never runs. The cadence is configuration:
 *
 *   backup.schedule.enabled   BACKUP_SCHEDULE_ENABLED  (default true)
 *   backup.schedule.at        BACKUP_SCHEDULE_AT       (default 02:30, server time)
 *
 * Registered from AppServiceProvider, like the other feature providers.
 */
class BackupServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (! (bool) config('backup.schedule.enabled', true)) {
                return;
            }

            $at = (string) config('backup.schedule.at', '02:30');

            if (preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/D', $at) !== 1) {
                $at = '02:30';
            }

            $schedule->command('backup:execute-encrypted-worm')
                ->dailyAt($at)
                ->name('backup-encrypted-database')
                // A crashed run must not block tomorrow's: the mutex expires after 6 hours.
                ->withoutOverlapping(360)
                ->onOneServer();
        });
    }
}
