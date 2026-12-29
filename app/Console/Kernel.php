<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('users:purge-deleted')->hourly()->withoutOverlapping();
        $schedule->command('trials:notify-ending')->dailyAt('09:00')->withoutOverlapping();
        // Last Monday-Sunday sign-ups by email, every Monday an hour before the 9 AM Pacific deadline.
        $schedule->command('reports:weekly-signups')
            ->weeklyOn(1, '8:00')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping();
        // Home Depot prices: 13 products every Monday, Wednesday and Friday night, longest-unchecked first, so the SerpApi
        // free plan (250 searches a month) is not used up.
        $schedule->command('homedepot:sync-prices --limit=13')
            ->cron('0 2 * * 1,3,5')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
