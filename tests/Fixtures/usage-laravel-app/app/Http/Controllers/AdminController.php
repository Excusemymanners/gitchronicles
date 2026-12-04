<?php

namespace App\Http\Controllers;

use App\Services\TaskList;

class AdminController extends Controller
{
    public function __invoke(TaskList $tasks): array
    {
        return $tasks->open();
    }
}
