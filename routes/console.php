<?php

use Illuminate\Support\Facades\Artisan;

Artisan::command('demo:reset', function () {
    if (! config('radcentria.demo_mode') && ! $this->confirm('DEMO_MODE is off. Reset the database anyway?')) {
        return 1;
    }

    $this->call('migrate:fresh', ['--seed' => true, '--force' => true]);
    $this->info('Demo data restored from the synthetic seed.');

    return 0;
})->purpose('Restore the synthetic demo seed (drops all data)');
