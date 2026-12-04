<?php

namespace App\Console\Commands;

use App\Models\Task;
use Illuminate\Console\Command;

class PruneTasks extends Command
{
    protected $signature = 'tasks:prune';

    public function handle(): void
    {
        Task::query()->whereNotNull('done_at')->delete();
    }
}
