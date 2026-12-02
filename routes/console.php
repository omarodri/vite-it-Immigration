<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('trash:purge --days=30')->daily()->at('03:00');
Schedule::job(new \App\Jobs\PullCalendarEventsJob)->everyFifteenMinutes();
Schedule::job(new \App\Jobs\AutoStopExpiredTimersJob)->everyMinute()->withoutOverlapping();

// Spec 76 F0 (R-D19, N12) — shared hosting (Hostinger) has no long-running
// processes: the queue is drained from the scheduler every minute. MUST stay the
// LAST entry so it also processes what earlier entries dispatched this minute.
// Cron (every minute): php /path/to/artisan schedule:run >> /dev/null 2>&1
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3 --queue=high,default')
    ->everyMinute()
    ->withoutOverlapping(5);
