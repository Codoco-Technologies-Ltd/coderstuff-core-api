<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('approvals:escalate')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('billing:run')->hourly()->withoutOverlapping(30);
// In the background, so a broker that is slow to answer does not delay other timed work.
Schedule::command('events:relay')->everyTenSeconds()->withoutOverlapping(1)->runInBackground();
