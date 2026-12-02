<?php

use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\AfterSignController;
use App\Http\Controllers\AgentController;
use App\Http\Controllers\Demo\DemoEntryController;
use App\Http\Controllers\Demo\SandboxController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\Patient\PatientCaseController;
use App\Http\Controllers\PatientQuestionController;
use App\Http\Controllers\Staff\CareTaskController;
use App\Http\Controllers\Staff\CaseController;
use App\Http\Controllers\Staff\FhirController;
use App\Http\Controllers\Staff\LibraryController;
use App\Http\Controllers\Staff\MriSafetyController;
use App\Http\Controllers\Staff\OrderController;
use App\Http\Controllers\Staff\PassportController;
use App\Http\Controllers\Staff\UrgentAlertController;
use App\Http\Controllers\Staff\WorklistController;
use App\Support\Release;
use Illuminate\Support\Facades\Route;

Route::get('/', LandingController::class)->name('home');
Route::get('about', fn () => Inertia\Inertia::render('about', ['repositoryUrl' => config('radcentria.repository_url'), 'release' => Release::info()]))->name('about');
// Team presentation (public, no login): the PDF is versioned in public/ so every deploy keeps it.
Route::get('presentation', fn () => response()->file(public_path('RadCentria_RSNA_2026.pdf'), [
    'Content-Type' => 'application/pdf',
    'Content-Disposition' => 'inline; filename="RadCentria_RSNA_2026.pdf"',
]))->name('presentation');
Route::get('version', fn () => response()->json(Release::info())->header('Cache-Control', 'no-store'))->name('version');

// UI language (cookie per browser; also saved on a real account). Never changes clinical data.
Route::post('locale', LocaleController::class.'@update')->middleware('throttle:30,1')->name('locale.update');

Route::post('demo/enter/{user}', [DemoEntryController::class, 'store'])->middleware('throttle:30,1')->name('demo.enter');
Route::post('demo/sandbox', [SandboxController::class, 'store'])->middleware('throttle:6,1')->name('demo.sandbox');

// QR target: reveals nothing without an authorized staff session.
Route::get('p', [PassportController::class, 'open'])->middleware('throttle:30,1')->name('passport.open.fragment');
Route::get('p/{token}', [PassportController::class, 'open'])->middleware('throttle:30,1')->where('token', '[A-Za-z0-9_-]{20,100}')->name('passport.open');

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', HomeController::class)->name('dashboard');

    // Patient (own cases only — enforced by policy).
    Route::middleware('role:patient')->prefix('my')->name('patient.')->group(function () {
        Route::get('/', [PatientCaseController::class, 'home'])->name('home');
        Route::get('cases/{case}', [PatientCaseController::class, 'show'])->name('case');
        Route::post('cases/{case}/intake', [PatientCaseController::class, 'saveIntake'])->name('intake');
        Route::post('cases/{case}/drafts/{fact}', [PatientCaseController::class, 'confirmDraft'])->name('drafts.confirm');
        Route::post('cases/{case}/passport', [PatientCaseController::class, 'issuePassport'])->name('passport.issue');
        Route::delete('cases/{case}/passport', [PatientCaseController::class, 'revokePassport'])->name('passport.revoke');
        // Explicit urgency: independent of the chat, the AI and the assistant quota.
        Route::post('cases/{case}/urgent', [PatientCaseController::class, 'raiseUrgent'])->middleware('throttle:10,1')->name('urgent');
        Route::post('cases/{case}/questions', [PatientQuestionController::class, 'store'])->middleware('throttle:20,1')->name('questions.store');
        Route::post('cases/{case}/questions/{question}/clarified', [PatientQuestionController::class, 'clarified'])->name('questions.clarified');
        Route::get('cases/{case}/calendar.ics', [PatientCaseController::class, 'calendar'])->name('calendar');
    });

    // Workflow actions: any role, authorized per case and action on the server.
    Route::post('cases/{case}/actions/{action}', [CaseController::class, 'action'])
        ->where('action', '[a-z_]{3,40}')->middleware('throttle:60,1')->name('cases.action');

    // Case assistant (step runner: one model call per request).
    Route::post('cases/{case}/agent', [AgentController::class, 'start'])->middleware('throttle:30,1')->name('agent.start');
    Route::post('agent-runs/{run}/step', [AgentController::class, 'step'])->middleware('throttle:60,1')->name('agent.step');

    // AfterSign Lite: reports and closed-loop follow-up (authorized per case and role in AfterSignService).
    Route::middleware('throttle:60,1')->group(function () {
        Route::post('cases/{case}/reports', [AfterSignController::class, 'saveReport'])->name('reports.save');
        Route::post('cases/{case}/reports/amend', [AfterSignController::class, 'amend'])->name('reports.amend');
        Route::post('cases/{case}/reports/release', [AfterSignController::class, 'release'])->name('reports.release');
        Route::post('cases/{case}/reports/extract', [AfterSignController::class, 'extract'])->middleware('throttle:10,1')->name('reports.extract');
        Route::post('cases/{case}/followups', [AfterSignController::class, 'createItem'])->name('followups.create');
        Route::post('cases/{case}/followups/none', [AfterSignController::class, 'confirmNone'])->name('followups.none');
        Route::post('followups/{item}/{transition}', [AfterSignController::class, 'transition'])
            ->where('transition', 'approve|reject|communicate|acknowledge-physician|acknowledge-patient|resolve')->name('followups.transition');
        Route::get('aftersign', [AfterSignController::class, 'dashboard'])->middleware('role:nurse,radiologist')->name('aftersign');
    });

    // Clinical staff.
    Route::middleware('role:nurse,technologist,radiologist')->group(function () {
        Route::get('worklist', WorklistController::class)->name('worklist');
        // Imaging Order Intelligence + Protocol Intelligence
        Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
        Route::post('orders', [OrderController::class, 'store'])->middleware('throttle:30,1')->name('orders.store');
        Route::post('orders/import-live', [OrderController::class, 'importLive'])->middleware('throttle:6,1')->name('orders.live');
        Route::get('orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::post('orders/{order}/amend', [OrderController::class, 'amend'])->name('orders.amend');
        Route::post('orders/{order}/verify', [OrderController::class, 'verify'])->name('orders.verify');
        Route::post('orders/{order}/decide', [OrderController::class, 'decide'])->name('orders.decide');
        Route::post('orders/{order}/link', [OrderController::class, 'link'])->name('orders.link');
        Route::post('orders/{order}/case-reviewed', [OrderController::class, 'caseReviewed'])->name('orders.case-reviewed');
        Route::post('cases/{case}/questions/{question}/answer', [PatientQuestionController::class, 'answer'])->name('questions.answer');
        Route::post('cases/{case}/urgent/{alert}/{step}', [UrgentAlertController::class, 'step'])
            ->whereNumber('alert')->whereIn('step', ['acknowledge', 'assess', 'refer'])->middleware('throttle:30,1')->name('urgent.step');
        Route::post('care-tasks/{task}/resolve', [CareTaskController::class, 'resolve'])->middleware('role:nurse,radiologist')->name('care-tasks.resolve');
        Route::get('cases/{case}', [CaseController::class, 'show'])->name('cases.show');
        Route::get('cases/{case}/protocol-recommendation', [CaseController::class, 'protocolRecommendation'])->middleware('throttle:30,1')->name('cases.protocol-recommendation');
        Route::post('cases/{case}/facts', [CaseController::class, 'facts'])->name('cases.facts');
        // MRI Safety Navigator (Sprint 5)
        Route::get('cases/{case}/mri-safety', [MriSafetyController::class, 'show'])->name('mri.show');
        Route::post('cases/{case}/mri-safety/implants', [MriSafetyController::class, 'store'])->name('mri.store');
        Route::post('cases/{case}/mri-safety/implants/{implant}', [MriSafetyController::class, 'revise'])->name('mri.revise');
        Route::post('cases/{case}/mri-safety/implants/{implant}/remove', [MriSafetyController::class, 'remove'])->name('mri.remove');
        Route::post('cases/{case}/mri-safety/implants/{implant}/verify', [MriSafetyController::class, 'verify'])->name('mri.verify');
        Route::get('passport/scan', [PassportController::class, 'scan'])->name('passport.scan');
        Route::post('passport/redeem', [PassportController::class, 'redeem'])->middleware('throttle:20,1')->name('passport.redeem');
        Route::post('passport/demo-handoff', [PassportController::class, 'handoff'])->middleware('throttle:20,1')->name('passport.handoff');
        Route::get('protocols', [LibraryController::class, 'protocols'])->name('protocols');
        Route::get('evidence', [LibraryController::class, 'evidence'])->name('evidence');
    });

    // SIIM FHIR import (nursing intake).
    Route::middleware('role:nurse')->group(function () {
        Route::get('fhir', [FhirController::class, 'index'])->name('fhir.index');
        Route::post('fhir/import', [FhirController::class, 'import'])->middleware('throttle:10,1')->name('fhir.import');
    });

    // Institution admin.
    Route::middleware('role:admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/', [AdminController::class, 'index'])->name('index');
        Route::put('settings', [AdminController::class, 'updateSettings'])->name('settings');
        // No web reset: restoring the seed drops every visitor's data. Use `php artisan demo:reset` over SSH.
    });
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
