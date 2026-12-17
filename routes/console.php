<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('duniamedia:about', fn () => $this->info('Dunia Media | RA Media digital platform'));

Schedule::command('signals:process-inbox')->everyMinute();
Schedule::command('signals:process-projections')->everyMinute();
