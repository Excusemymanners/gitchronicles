<?php

use App\Support\Role;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The scheduled check for new commits (Faza 9): `repositories:check-updates` asks GitHub for the newest
// commit of every ready repository and starts an incremental update where it changed. When it runs is
// a cron expression in config (UPDATES_CHECK_CRON, off by default — see config/gitchronicle.php).
// Locally the scheduler itself must be running: php artisan schedule:work.
if (filled(config('gitchronicle.incremental.check_cron'))) {
    Schedule::command('repositories:check-updates')
        ->cron(config('gitchronicle.incremental.check_cron'))
        ->when(fn (): bool => Role::canProcess())
        ->withoutOverlapping();
}

// „Descoperă” (bonus): once a day, write down the stars of the watched repositories. The hour and the
// switch come from config/gitchronicle.php (DISCOVER_SCHEDULE_TIME, DISCOVER_SCHEDULE_ENABLED); the switch
// is checked at run time. Locally the scheduler runs with `php artisan schedule:work`.
Schedule::command('discover:refresh')
    ->dailyAt(config('gitchronicle.discover.schedule_time'))
    ->when(fn (): bool => (bool) config('gitchronicle.discover.schedule_enabled'))
    ->withoutOverlapping();

// „Top săptămânal”: every Monday, after that morning's star counts, the ten repositories of the week are picked and sent to
// be documented (config gitchronicle.weekly). A worker skips it: it gets them as requests from the public server.
Schedule::command('weekly:pick')
    ->weeklyOn(1, config('gitchronicle.weekly.schedule_time'))
    ->when(fn (): bool => (bool) config('gitchronicle.weekly.schedule_enabled') && ! Role::isWorker())
    ->withoutOverlapping();

// Fresh data for the „Consultanță” reports (config gitchronicle.consulting):
// - weekly, on Monday night, the community Semgrep rules are refreshed (scanners/update-rules.sh keeps the
//   previous copy until the new one validates and writes the date and revisions the page shows);
// - every day the reports older than stale_after_days (7) are made again, so a report is never much older
//   than a week: new vulnerabilities are published every day. It runs after the rules refresh.
Schedule::exec('bash scanners/update-rules.sh')
    ->weeklyOn(1, '03:30')
    ->when(fn (): bool => (bool) config('gitchronicle.consulting.rules_update_schedule') && Role::canProcess())
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('repositories:consult --stale')
    ->dailyAt(config('gitchronicle.consulting.stale_schedule_time'))
    ->when(fn (): bool => Role::canProcess())
    ->withoutOverlapping();

// The database cache store deletes an expired row only when its key is read again, so the keys of the rate
// limiters (one per visitor) would pile up: once a day the expired rows are deleted.
Schedule::command('cache:prune-expired')->daily()->withoutOverlapping();

// The public server and its worker (GITCHRONICLE_ROLE):
// - the worker pulls the repository requests of the public server every 5 minutes (the scheduler also runs it once when
//   `composer run dev` starts); the role is checked when it is due, so the same code base serves every role;
// - the public server deletes closed requests and their email addresses after 30 days, and abandoned uploads.
Schedule::command('public:pull')->everyFiveMinutes()->withoutOverlapping()->when(fn (): bool => Role::isWorker());
Schedule::command('public:prune')->daily()->withoutOverlapping()->when(fn (): bool => Role::isPublic());
Schedule::command('public:release-stale')->everyTenMinutes()->withoutOverlapping()->when(fn (): bool => Role::isPublic());
