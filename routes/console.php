<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('pixelforge:reconcile')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::command('credits:check')->everyMinute()->withoutOverlapping(5)->onOneServer();
