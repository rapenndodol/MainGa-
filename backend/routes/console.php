<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('prices:check')->everySixHours();

// Siapkan rotasi katalog lebih awal agar pengguna tidak menunggu pool dibangun.
Schedule::command('catalog:rotate')->dailyAt('02:30');
