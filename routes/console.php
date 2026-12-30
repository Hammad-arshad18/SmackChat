<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('smackchat:prune-history')->daily();
Schedule::command('smackchat:prune-candidates')->dailyAt('03:30');
Schedule::command('smackchat:backup')->dailyAt('02:15');
Schedule::command('smackchat:sweep-calls')->everyMinute();
Schedule::command('smackchat:close-polls')->everyMinute();
Schedule::command('smackchat:post-scheduled')->everyMinute()->withoutOverlapping(5);
Schedule::command('smackchat:close-days')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('smackchat:build-attendance')->everyMinute()->withoutOverlapping(10);
Schedule::command('smackchat:check-connectors')->everyFiveMinutes();
Schedule::command('smackchat:show-payslips')->hourly();
Schedule::command('smackchat:remind-gate-passes')->hourly();
Schedule::command('smackchat:remind-expiries')->hourly()->withoutOverlapping(30);
// Last: it may take minutes, and what comes after it in the same run would wait.
Schedule::command('smackchat:move-files')->everyMinute()->withoutOverlapping(15);
