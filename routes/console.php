<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('smackchat:prune-history')->daily();
Schedule::command('smackchat:backup')->dailyAt('02:15');
Schedule::command('smackchat:sweep-calls')->everyMinute();
Schedule::command('smackchat:close-days')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('smackchat:build-attendance')->everyMinute()->withoutOverlapping(10);
Schedule::command('smackchat:check-connectors')->everyFiveMinutes();
