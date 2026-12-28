<?php

namespace App\Console;

use App\Services\HostHealthService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // اجرای دستور پاکسازی هر ساعت
        $schedule->command('uploads:cleanup')->hourly();

        // بررسی خودکار فضای دیسک و پاکسازی temp_uploads در صورت پر شدن بیش از ۹۰ درصد
        $schedule->call(function (HostHealthService $hostHealthService): void {
            $hostHealthService->cleanupTempUploadsIfDiskFull(90.0, true);
        })->name('host-health-auto-cleanup-temp-uploads')->everyFifteenMinutes()->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
