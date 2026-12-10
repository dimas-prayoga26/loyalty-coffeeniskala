<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Cards past their validity become Expired (stamping, redeeming and the
// card page also close them the moment they are used). Needs "php artisan
// schedule:run" every minute from cron in production; locally
// "php artisan schedule:work". Stamps a POS couldn't deliver are sent again
// by that POS (pos-backend), not fetched from here.
Schedule::command('loyalty:expire-cards')->hourly();
