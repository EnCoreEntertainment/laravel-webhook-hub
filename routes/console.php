<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

Schedule::command('webhook-hub:cleanup')->hourly()->withoutOverlapping();
Schedule::command('webhook-hub:reopen-stale')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=168')->daily()->withoutOverlapping();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
