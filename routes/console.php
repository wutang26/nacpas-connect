<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(
    'payments:reconcile-fastlipa --apply --limit=25 --min-age=1'
)->everyMinute()->withoutOverlapping(5);

Schedule::command('wifi-sessions:expire --limit=500')
    ->everyMinute()
    ->withoutOverlapping(2);
