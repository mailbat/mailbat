<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('campaigns:send-due')->everyMinute()->withoutOverlapping(10);
Schedule::command('mailbat:prune')->dailyAt('03:00')->withoutOverlapping();
