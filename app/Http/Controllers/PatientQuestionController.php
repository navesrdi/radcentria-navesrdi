<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\CaseAccess;
use App\Domain\Workflow\WorkflowException;
use App\Enums\Role;
use App\Models\ImagingCase;
use App\Models\PatientQuestion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** "My Questions": the patient asks a member of the care team; staff answer; the patient marks it clarified. */
class PatientQuestionController extends Controller
{
    private function ownCase(Request $request, ImagingCase $case): void
    {
        abort_unless($request->user()->role === Role::Patient && $case->patient?->user_id === $request->user()->id, 403);
    }

    public function store(Request $request, ImagingCase $case): RedirectResponse
    {
        $this->ownCase($request, $case);
        $d = $request->validate(['audience' => ['required', 'in:'.implode(',', PatientQuestion::AUDIENCES)], 'body' => ['required', 'string', 'max:1000']]);
        // The same open question to the same person is not duplicated.
        $dup = PatientQuestion::where('imaging_case_id', $case->id)->where('audience', $d['audience'])->where('status', 'open')
            ->where('body', trim($d['body']))->exists();
        if (! $dup) {
            PatientQuestion::create(['imaging_case_id' => $case->id, 'author_id' => $request->user()->id, 'audience' => $d['audience'], 'body' => trim($d['body'])]);
            AuditLogger::record('patient_question.created', $request->user(), $case, [$d['audience']]);
        }

        return back()->with('success', __('Your question was saved for your care team. For symptoms right now, use "I have symptoms now".'));
    }

    public function clarified(Request $request, ImagingCase $case, PatientQuestion $question): RedirectResponse
    {
        $this->ownCase($request, $case);
        abort_unless($question->imaging_case_id === $case->id, 404);
        $question->update(['status' => 'clarified', 'clarified_at' => now()]);
        AuditLogger::record('patient_question.clarified', $request->user(), $case, ['status']);

        return back()->with('success', __('Marked as clarified.'));
    }

    public function answer(Request $request, ImagingCase $case, PatientQuestion $question): RedirectResponse
    {
        abort_unless(CaseAccess::canView($request->user(), $case) && in_array($request->user()->role->value, PatientQuestion::AUDIENCES, true), 403);
        abort_unless($question->imaging_case_id === $case->id, 404);
        $d = $request->validate(['answer' => ['required', 'string', 'max:2000']]);

        DB::transaction(function () use ($question, $request, $d) {
            $fresh = PatientQuestion::whereKey($question->id)->lockForUpdate()->first();
            if ($fresh->status !== 'open') {
                throw new WorkflowException(__('This question was already answered.'));
            }
            $fresh->update(['answer' => trim($d['answer']), 'answered_by' => $request->user()->id, 'answered_at' => now(), 'status' => 'answered']);
        });
        AuditLogger::record('patient_question.answered', $request->user(), $case, ['answer']);

        return back()->with('success', __('Answer sent to the patient (inside the platform).'));
    }
}
