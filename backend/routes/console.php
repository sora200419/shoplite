<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Run by the `scheduler` service (`php artisan schedule:work`, docker-compose.yml). An order is
// therefore cancelled at most about a minute after it expires. withoutOverlapping() keeps its
// lock in the default cache store (Redis), so a slow run is never started twice. The lock
// expires after 5 minutes (the default is 24 hours): if a run is killed (SIGKILL, OOM, crash)
// and leaves its lock in the persisted Redis, expired orders wait at most that long, not a day.
Schedule::command('shoplite:cancel-expired-orders')->everyMinute()->withoutOverlapping(5);

// Horizon's dashboard charts (throughput and run time per queue and job) come from these snapshots.
Schedule::command('horizon:snapshot')->everyFiveMinutes();
