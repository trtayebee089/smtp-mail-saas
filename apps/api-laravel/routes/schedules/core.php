<?php

use Illuminate\Support\Facades\Schedule;

/*
 * Core module (mailboxes and provisioning). The Node worker re-queued live provisioning jobs when it started;
 * here a sweep does it for jobs nothing has touched for 15 minutes (lost from the queue, or left waiting for
 * their provider). A job that is still queued is not run twice: it claims itself in the database.
 */
Schedule::command('provisioning:recover --stale=15')->everyTenMinutes()->withoutOverlapping();
