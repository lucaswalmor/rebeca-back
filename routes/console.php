<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('xai:check-low-balance')->everyFifteenMinutes();

if (config('database-backup.enabled')) {
    Schedule::command('backup:database')
        ->dailyAt(config('database-backup.time'))
        ->timezone(config('database-backup.timezone'))
        ->withoutOverlapping(120);
}
