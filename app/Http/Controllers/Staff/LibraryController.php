<?php

namespace App\Http\Controllers\Staff;

use App\Domain\Cases\CasePresenter;
use App\Domain\Evidence\EvidenceCatalog;
use App\Domain\Screening\ScreeningEngine;
use App\Http\Controllers\Controller;
use App\Models\Protocol;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LibraryController extends Controller
{
    public function protocols(Request $request, CasePresenter $presenter): Response
    {
        return Inertia::render('staff/protocols', [
            'protocols' => Protocol::where('institution_id', $request->user()->institution_id)->orderBy('modality')->orderBy('code')->get()
                ->map(fn ($p) => $presenter->protocol($p)),
            'modalities' => \App\Domain\Protocols\ModalityLibrary::MODALITIES,
            'modules' => collect(\App\Domain\Protocols\ModalityLibrary::modules())
                ->map(fn ($m) => ['title' => __($m['title']), 'detail' => __($m['detail'])] + $m)->values(),
        ]);
    }

    public function evidence(): Response
    {
        return Inertia::render('staff/evidence', [
            'evidence' => EvidenceCatalog::all()->map(fn ($s) => EvidenceCatalog::card($s)),
            'ruleset' => ScreeningEngine::describe(),
        ]);
    }
}
