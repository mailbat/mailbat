<?php

use App\Actions\BounceMailbox\OpenBounceMailbox;
use App\Models\Setting;
use Illuminate\Support\Facades\Schedule;

Schedule::command('campaigns:send-due')->everyMinute()->withoutOverlapping(10);
Schedule::command('mailbat:backup')->dailyAt('02:30')->withoutOverlapping()->when(fn (): bool => Setting::backsUpDaily());
Schedule::command('mailbat:prune')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('mailbat:check-bounces')->everyFiveMinutes()->withoutOverlapping(10)->when(fn (): bool => OpenBounceMailbox::isConfigured());
