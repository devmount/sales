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
        // Process queued jobs like backups without a permanent worker
        $schedule->command('queue:work --stop-when-empty --timeout=300')->everyMinute()->withoutOverlapping(10);
        // Remove old backups according to the cleanup strategy in config/backup.php
        $schedule->command('backup:clean')->daily();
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
