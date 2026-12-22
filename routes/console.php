<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('orders:close-stale')->hourly();

// Morning after a full trading day, so the summary never cuts a service in half.
Schedule::command('notifications:digest')->dailyAt('08:00');
