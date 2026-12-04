<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Services\TaskList;

class TaskController extends Controller
{
    public function index(TaskList $tasks): array
    {
        return $tasks->open();
    }

    public function store(): Task
    {
        return Task::create(['title' => request('title')]);
    }
}
