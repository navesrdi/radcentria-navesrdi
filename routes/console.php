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

Artisan::command('siim:check', function () {
    $client = app(\App\Domain\Fhir\SiimFhirClient::class);
    if ($client->keyLooksWrong()) {
        $this->warn('SIIM_API_KEY does not start with "siimrsna_" (event keys do). The key itself is not shown.');
    }
    $r = $client->get('Patient', ['name' => 'SIIM', '_count' => 1]);
    $this->line($r['ok'] ? 'SIIM FHIR: live OK (HTTP '.$r['status'].')' : 'SIIM FHIR: offline — '.$r['reason']);

    return $r['ok'] ? 0 : 1;
})->purpose('Check the SIIM FHIR connection (one request; never prints the key)');
