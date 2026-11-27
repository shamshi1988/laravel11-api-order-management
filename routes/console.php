<?php

use Illuminate\Support\Facades\Schedule;

// Release stock held by unpaid orders. Runs every minute so an order is cancelled
// at most ~1 minute after its 30-minute payment window closes.
Schedule::command('orders:cancel-stale')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground();
