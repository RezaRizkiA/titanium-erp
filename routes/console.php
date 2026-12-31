<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('idempotency:prune')
    ->dailyAt('02:30')
    ->timezone((string) config('demo.reset_timezone', 'Asia/Jakarta'));

if ((bool) config('demo.enabled', false)) {
    Schedule::useCache('file');

    Schedule::command('demo:reset')
        ->dailyAt((string) config('demo.reset_time', '03:00'))
        ->timezone((string) config('demo.reset_timezone', 'Asia/Jakarta'))
        ->withoutOverlapping();
}

if ((bool) config('activitylog.auto_clean_enabled', false) && ! (bool) config('demo.enabled', false)) {
    Schedule::command('activitylog:clean --force')
        ->sundays()
        ->at('04:00')
        ->timezone((string) config('demo.reset_timezone', 'Asia/Jakarta'));
}
