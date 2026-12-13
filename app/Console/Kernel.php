<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // The cron job only runs the scheduler once a day at 03:00, so every task has to be due at that time
        $schedule->command('backup:run')->weeklyOn(1, '03:00');
        // Remove old backups according to the cleanup strategy in config/backup.php
        $schedule->command('backup:clean')->dailyAt('03:00');
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
