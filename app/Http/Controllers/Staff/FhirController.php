<?php

namespace App\Http\Controllers\Staff;

use App\Domain\Fhir\FhirImporter;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class FhirController extends Controller
{
    public function index(FhirImporter $importer): Response
    {
        return Inertia::render('staff/fhir', $importer->listPatients() + [
            'baseUrl' => config('radcentria.siim.fhir_base_url'),
        ]);
    }

    public function import(Request $request, FhirImporter $importer): RedirectResponse
    {
        $data = $request->validate([
            'fhir_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9\-\.]{1,64}$/'],
            'source' => ['nullable', 'in:live,fixture'],
        ]);
        $case = $importer->import($data['fhir_id'], $request->user(), $data['source'] ?? null);

        return redirect()->route('cases.show', $case)->with('success', __('Imported into a new case. Provenance is shown on each imported fact.'));
    }
}
