<?php

// Artisan commands live in app/Console/Commands (auto-discovered).
// Schedules: one file per module in routes/schedules/*.php, each using the Schedule facade.
foreach (glob(__DIR__.'/schedules/*.php') ?: [] as $moduleSchedule) {
    require $moduleSchedule;
}
