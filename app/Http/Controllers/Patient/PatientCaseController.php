<?php

namespace App\Http\Controllers\Patient;

use App\Domain\AfterSign\AfterSignPresenter;
use App\Domain\Cases\CasePresenter;
use App\Domain\Cases\FactCatalog;
use App\Domain\Cases\FactService;
use App\Domain\Cases\FactSource;
use App\Domain\Facility\FacilityGuide;
use App\Domain\Passport\PassportService;
use App\Domain\Safety\UrgencyService;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\WorkflowException;
use App\Http\Controllers\Controller;
use App\Models\CareTask;
use App\Models\CaseFact;
use App\Models\ImagingCase;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class PatientCaseController extends Controller
{
    public function home(Request $request): RedirectResponse|Response
    {
        $cases = ImagingCase::whereHas('patient', fn ($q) => $q->where('user_id', $request->user()->id))
            ->orderByDesc('id')->get();
        if ($cases->count() === 1) {
            return redirect()->route('patient.case', $cases->first());
        }

        return Inertia::render('patient/home', [
            'cases' => $cases->map(fn ($c) => ['id' => $c->id, 'examName' => __($c->exam_name), 'stateLabel' => $c->state->label(), 'scheduledAt' => $c->scheduled_at?->toIso8601String()]),
        ]);
    }

    public function show(Request $request, ImagingCase $case, CasePresenter $presenter, PassportService $passports): Response
    {
        Gate::authorize('answerIntake', $case);
        $active = $passports->activeForPatient($case);
        $qr = null;
        if (($active['status'] ?? null) === 'active') {
            $qr = $this->qrSvg(route('passport.open.fragment').'#t='.$active['token']);
        }

        return Inertia::render('patient/case', $presenter->patientView($case) + [
            'aftersign' => app(AfterSignPresenter::class)->forPatient($case),
            'passport' => $case->state === CaseState::Draft ? null : [
                'status' => $active['status'] ?? 'none',
                'code' => $active['code'] ?? null,
                'expiresAt' => $active['expiresAt'] ?? null,
                'qrSvg' => $qr,
            ],
        ]);
    }

    /** Patient answers / direct edits to the checklist (only before submission). */
    public function saveIntake(Request $request, ImagingCase $case, FactService $facts): RedirectResponse
    {
        Gate::authorize('answerIntake', $case);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.key' => ['required', 'string', 'max:60'],
            'items.*.value' => ['required', 'string', 'max:1000'],
        ]);
        if ($case->state !== CaseState::Draft) {
            throw new WorkflowException(__('Your pre-screening was already submitted. Please tell the staff about any changes.'));
        }
        $allowed = array_keys(FactCatalog::patientQuestionsFor($case));
        foreach ($data['items'] as $item) {
            abort_unless(in_array($item['key'], $allowed, true), 422);
        }
        $facts->record($case, $request->user(), FactSource::PatientReported, $data['items'], (int) $data['version']);

        return back();
    }

    public function confirmDraft(Request $request, ImagingCase $case, CaseFact $fact, FactService $facts): RedirectResponse
    {
        Gate::authorize('answerIntake', $case);
        // The draft id identifies exactly what is confirmed, so no case-version check is needed here.
        $data = $request->validate(['accept' => ['required', 'boolean']]);
        abort_unless($fact->imaging_case_id === $case->id && $fact->status === 'draft', 404);
        if ($case->state !== CaseState::Draft) {
            throw new WorkflowException(__('Your pre-screening was already submitted.'));
        }
        if ($data['accept']) {
            $facts->confirmDraft($case, $fact, $request->user());
        } else {
            $fact->status = 'rejected';
            $fact->save();
        }

        return back();
    }

    /**
     * Calendar file (.ics) for the appointment. No clinical detail in the title or description by default (a calendar
     * may be shared or synced); times are written in UTC so every calendar converts them to the device's time zone.
     */
    public function calendar(Request $request, ImagingCase $case): \Symfony\Component\HttpFoundation\Response
    {
        Gate::authorize('view', $case);
        abort_unless($case->scheduled_at !== null, 404);
        $facility = FacilityGuide::for($case->institution);
        $start = $case->scheduled_at->copy()->utc();
        $esc = fn (string $v) => str_replace([chr(92), ';', ',', "\n"], [chr(92).chr(92), chr(92).';', chr(92).',', chr(92).'n'], $v);
        $desc = __('Imaging appointment at :institution. Arrive :min minutes early and bring: :docs', [
            'institution' => $case->institution->name, 'min' => $facility['arrive_minutes_before'], 'docs' => $facility['documents'],
        ]);
        $lines = [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//RadCentria//Hackathon prototype//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:radcentria-case-'.$case->id.'-'.$start->format('Ymd\THis\Z').'@radcentria.invalid',
            'DTSTAMP:'.now()->utc()->format('Ymd\THis\Z'),
            'DTSTART:'.$start->format('Ymd\THis\Z'),
            'DTEND:'.$start->copy()->addHour()->format('Ymd\THis\Z'),
            'SUMMARY:'.$esc(__('Imaging appointment')),
            'LOCATION:'.$esc(trim($case->institution->name.' · '.($facility['address'] ?? $facility['unit']))),
            'DESCRIPTION:'.$esc($desc),
        ];
        if ($request->boolean('reminder', true)) {
            array_push($lines, 'BEGIN:VALARM', 'TRIGGER:-P1D', 'ACTION:DISPLAY', 'DESCRIPTION:'.$esc(__('Imaging appointment tomorrow')), 'END:VALARM');
        }
        array_push($lines, 'END:VEVENT', 'END:VCALENDAR');

        return response(implode("\r\n", $lines)."\r\n", 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="imaging-appointment.ics"',
        ]);
    }

    /** "I have symptoms now": raises an urgent alert for the care team. Works without the assistant or AI. */
    public function raiseUrgent(Request $request, ImagingCase $case, UrgencyService $urgency): RedirectResponse
    {
        Gate::authorize('answerIntake', $case);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $result = $urgency->raise($case, $request->user(), 'patient_button', $data['note'] ?? 'Patient sent an urgent alert ("Need help now?")');

        // Confirmed only after the record exists; no promise of immediate care or continuous monitoring.
        return back()->with('success', $result instanceof CareTask
            ? __('Recorded as a task for your care team at :institution, who will review it. This app is not monitored continuously and does not replace emergency services: if you feel in danger, call your local emergency number now.', ['institution' => $case->institution->name])
            : __('Alert recorded and visible to your care team at :institution. This app does not replace emergency services: if you feel in danger, call your local emergency number now.', ['institution' => $case->institution->name]));
    }

    public function issuePassport(Request $request, ImagingCase $case, PassportService $passports): RedirectResponse
    {
        Gate::authorize('answerIntake', $case);
        if ($case->state === CaseState::Draft || $case->state->isTerminal()) {
            throw new WorkflowException(__('A passport is available after you submit your pre-screening.'));
        }
        $passports->issue($case, $request->user());

        return back()->with('success', __('New Imaging Passport issued. Any previous one no longer works.'));
    }

    public function revokePassport(Request $request, ImagingCase $case, PassportService $passports): RedirectResponse
    {
        Gate::authorize('answerIntake', $case);
        $passports->revoke($case, $request->user());

        return back()->with('success', __('Passport revoked.'));
    }

    private function qrSvg(string $url): string
    {
        $renderer = new ImageRenderer(new RendererStyle(240, 1), new SvgImageBackEnd);

        return (new Writer($renderer))->writeString($url);
    }
}
