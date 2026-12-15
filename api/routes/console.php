<?php
// Console commands are discovered in app/Console/Commands.

\Illuminate\Support\Facades\Schedule::command('sto:deliver-revocations')->everyMinute()->withoutOverlapping(10);
