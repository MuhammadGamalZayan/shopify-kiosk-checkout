<?php

use Illuminate\Support\Facades\Schedule;

/*
| Shared hosting cron (every minute):  php /path/to/artisan schedule:run
*/
Schedule::command('kiosk:retry')->everyMinute()->withoutOverlapping(5);
