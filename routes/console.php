<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Expiry sweep (plan 4.2): idempotent catch-up scan. Hourly so
// each branch's local-midnight expiry is marked promptly in its
// own timezone; allocation re-checks expiry inside the
// deduction transaction, so a missed run is never unsafe.
// Passes are bounded per branch; branches sweep sequentially,
// so at very large branch counts a run can exceed the hour and
// withoutOverlapping skips (not queues) the next run — marking
// and sweep-opened alerts are delayed, never unsafe.
Schedule::command('inventory:mark-expired-batches')
    ->hourly()
    ->withoutOverlapping();
