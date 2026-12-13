<?php

namespace App\Console\Commands;

use App\Support\Role;
use App\Weekly\WeeklyTop;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Picks the „Top săptămânal” of the current week and sends its repositories to be documented (App\Weekly\WeeklyTop):
 *
 *     php artisan weekly:pick             # this week
 *     php artisan weekly:pick --dry-run   # only show what would be picked
 *
 * The Laravel Scheduler runs it every Monday (routes/console.php, WEEKLY_TOP_SCHEDULE_* in config). It does nothing on
 * a worker: there the requests arrive from the public server.
 */
#[Signature('weekly:pick {--dry-run : Show the top without writing it or sending anything}')]
#[Description('Pick the ten repositories of the week and send them to be documented')]
class PickWeeklyTop extends Command
{
    public function handle(WeeklyTop $top): int
    {
        if (Role::isWorker()) {
            $this->error('The weekly top is picked on the public server; this computer only processes its requests.');

            return self::FAILURE;
        }

        $week = WeeklyTop::weekOf(CarbonImmutable::now());

        try {
            $picks = $top->pick($week, fn (string $line) => $this->line("  {$line}"), (bool) $this->option('dry-run'));
        } catch (RuntimeException $exception) {
            Log::warning('weekly:pick failed.', ['week' => $week->toDateString(), 'error' => $exception->getMessage()]);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($picks->isEmpty()) {
            $this->warn('The „Descoperă” ranking is empty: run discover:refresh first.');

            return self::FAILURE;
        }

        Log::info('weekly:pick finished.', ['week' => $week->toDateString(), 'picked' => $picks->pluck('full_name')->all(), 'dry_run' => (bool) $this->option('dry-run')]);
        $this->info("Week of {$week->toDateString()}: {$picks->count()} repositories.");

        return self::SUCCESS;
    }
}
