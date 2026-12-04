<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('tasks:prune')->daily();
