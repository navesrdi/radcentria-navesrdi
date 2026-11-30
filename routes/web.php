<?php

use App\Http\Controllers\Demo\DemoEntryController;
use App\Http\Controllers\LandingController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', LandingController::class)->name('home');

Route::post('demo/enter/{user}', [DemoEntryController::class, 'store'])
    ->middleware('throttle:30,1')
    ->name('demo.enter');

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', function () {
        $user = request()->user()->load('institution');

        return Inertia::render('dashboard', [
            'role' => $user->role->value,
            'roleLabel' => $user->role->label(),
            'institution' => $user->institution ? [
                'name' => $user->institution->name,
                'presetLabel' => $user->institution->preset->label(),
                'presetSummary' => $user->institution->preset->summary(),
            ] : null,
        ]);
    })->name('dashboard');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
