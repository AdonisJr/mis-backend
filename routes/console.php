<?php

use App\Console\Commands\AccrueLeaveCommand;
use App\Console\Commands\PurgeApplicantsCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(AccrueLeaveCommand::class)->dailyAt('00:30')->withoutOverlapping();
Schedule::command(PurgeApplicantsCommand::class)->dailyAt('01:00')->withoutOverlapping();
