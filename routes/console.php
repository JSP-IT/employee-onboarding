<?php

use Illuminate\Support\Facades\Schedule;

// Deletes archived plans after the retention period. Requires the Laravel scheduler: a cron entry
// "* * * * * php artisan schedule:run", or "php artisan schedule:work" (the "scheduler" service in compose.yaml).
Schedule::command('onboarding:purge-archived')
    ->dailyAt('03:15')
    ->withoutOverlapping(30);
