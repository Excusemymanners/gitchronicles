<?php

namespace App\Services;

use App\Models\Task;

class TaskList
{
    public function open(): array
    {
        return Task::query()->whereNull('done_at')->get()->all();
    }
}
