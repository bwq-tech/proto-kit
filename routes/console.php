<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('conversions:prune-expired')
    ->hourly()
    ->withoutOverlapping();
