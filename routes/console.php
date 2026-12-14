<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled tasks
|--------------------------------------------------------------------------
|
| Run by the `scheduler` service in docker-compose.yml (`php artisan
| schedule:work`). Before it existed, nothing time-based had anywhere to run
| at all — see roadmap 5.2.
|
| Two rules for anything added here:
|
|  - **Guard every task with withoutOverlapping().** Under database-per-tenant
|    a task iterates every tenant, so its runtime grows with the customer base.
|    A task that starts taking longer than its own interval would otherwise
|    pile up copies of itself until the host gives out.
|  - **A task that touches tenant data must iterate tenants explicitly**
|    (RunForEachTenantUseCase). Laravel's own maintenance commands run against
|    the default connection, which under this architecture reaches none of the
|    data that matters — `sanctum:prune-expired` is exactly that trap, which is
|    why tenant:prune-tokens exists instead.
|
*/

// Feeds the readiness probe's `tenant_databases` check. Ten minutes against a
// 30-minute staleness threshold, so two consecutive misses are needed before
// the probe complains — one skipped run is not an incident.
Schedule::command('tenant:health-check')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->runInBackground();

// Expired tokens are dead for authentication but stay in the table forever.
// GodAdmin support sessions (5.6) make this matter: they mint short-lived
// tokens continuously.
Schedule::command('tenant:prune-tokens')
    ->dailyAt('03:00')
    ->withoutOverlapping();

// Date holds (root docs/28 §3.2) that lapsed are marked released. Tidying,
// not the rule: a lapsed hold already stops blocking at its expiry, on every
// query, whether or not this has run.
Schedule::command('bookings:expire-holds')
    ->hourly()
    ->withoutOverlapping();

// Reminders and notices (root docs/33): holds ending or lapsed, proposals
// expiring or expired, the menu choice closing, charges due or overdue.
// Hourly, because the rule lives in the command: each tenant's hours
// (09:00-20:00 in its own time zone), and a reminder that became due
// overnight goes out on the first run inside them. The ledger makes a
// second run, or an overlapping one, send nothing twice.
Schedule::command('reminders:send')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();

// Import and export housekeeping (CRM roadmap Phase 3): an export file
// lives 24 hours, an import nobody ran a week, and a step whose chain died
// is closed as failed rather than left reading "importing" for ever.
Schedule::command('data-transfer:prune')
    ->hourly()
    ->withoutOverlapping();

// The customer platform's outbox (root docs/29 §5.3): rows are queued for
// delivery the moment their change commits; this is the safety net for what
// the queue missed and for every retry whose time has come. It also forgets
// Idempotency-Key answers older than 24 hours.
Schedule::command('platform:deliver-outbox')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

// Horizon's own metrics snapshot — without it the dashboard's throughput and
// wait-time graphs stay empty.
Schedule::command('horizon:snapshot')->everyFiveMinutes();

// Backups (5.3). Prune first, so the night's dumps land in room that has
// already been made — a capacity ceiling should cost the oldest copy, not
// tonight's.
Schedule::command('backup:prune')
    ->dailyAt('02:30')
    ->withoutOverlapping();

// Hourly, not daily: the command itself enforces each plan's
// `limits.backup_frequency_hours`, so one schedule serves a daily plan and a
// weekly one without a second entry. runInBackground() keeps a slow tenant from
// delaying everything else due in the same minute.
Schedule::command('backup:run')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();

// Alerting (5.1.E). The detection has existed since 5.1; this is the run that
// actually tells someone.
//
// Every five minutes, and the noise control lives in DispatchHealthAlertsUseCase
// rather than in this interval: alerting only when the check runs rarely would
// mean noticing an outage late, while alerting on every run would mean nobody
// reads them. Two consecutive failures are required before the first message,
// and an unresolved problem repeats only every few hours.
//
// --alert is passed ONLY here. A human running `health:check` to see what is
// wrong must not, by looking, page everyone else.
Schedule::command('health:check --alert')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();
