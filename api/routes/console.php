<?php
// Console commands are discovered in app/Console/Commands.

if (config('sto_integration.revocation_worker', false)) {
    \Illuminate\Support\Facades\Schedule::command('sto:deliver-revocations')->everyMinute()->withoutOverlapping(10);
}
