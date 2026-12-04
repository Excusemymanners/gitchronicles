<?php

namespace App\Http\Controllers;

use App\Services\TaskList;

class HomeController extends Controller
{
    public function index(TaskList $tasks): string
    {
        return view('home', ['tasks' => $tasks->open()]);
    }
}
