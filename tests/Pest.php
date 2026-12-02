<?php

use App\Domain\Workflow\ClinicalGuard;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\ReportVersion;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    // Safety net (Sprint 5): no test may ever reach a paid or external service. Any HTTP request that is not
    // explicitly faked fails the test, and the AI / SIIM keys are blanked even if a real key exists in .env.
    ->beforeEach(function () {
        Http::preventStrayRequests();
        config(['radcentria.ai.api_key' => null, 'radcentria.siim.api_key' => null]);
    })
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function seedDemo(): void
{
    config(['radcentria.demo_mode' => true]);
    test()->seed(DemoSeeder::class);
}

/** A real (non-synthetic) institution admin account, as a deployment would create it. */
function realAdmin(string $slug): User
{
    $inst = Institution::where('slug', $slug)->firstOrFail();
    $u = new User(['name' => 'Real Admin', 'email' => 'real-admin-'.$slug.'@example.test', 'password' => bcrypt(str()->random(24))]);
    $u->forceFill(['role' => 'admin', 'institution_id' => $inst->id, 'is_demo' => false])->save();

    return $u;
}

function demoUser(string $slug, string $role): User
{
    return User::whereHas('institution', fn ($q) => $q->where('slug', $slug))
        ->where('role', $role)->where('is_demo', true)->orderBy('id')->firstOrFail();
}

/** AfterSign: the report version a page shows ({report_version_id, report_version}) — latest by default. */
function reportSeen(ImagingCase $case, ?int $version = null): array
{
    $r = ReportVersion::where('imaging_case_id', $case->id)->when($version, fn ($q) => $q->where('version', $version))->orderByDesc('version')->firstOrFail();

    return ['report_version_id' => $r->id, 'report_version' => $r->version];
}

function scenarioCase(string $slug, string $scenario): ImagingCase
{
    return ImagingCase::whereHas('institution', fn ($q) => $q->where('slug', $slug))
        ->where('scenario', $scenario)->orderBy('id')->firstOrFail();
}

/** The radiologist who authorizes this case's protocol (radiologist-led workflow). */
function caseRadiologist(ImagingCase $case): User
{
    return User::find($case->assigned_radiologist_id)
        ?? User::where('institution_id', $case->institution_id)->where('role', 'radiologist')->where('is_demo', true)->orderBy('id')->firstOrFail();
}

/**
 * Institutional option: let a nurse (as well as a radiologist) resolve an urgent alert after a documented assessment.
 * Saved by a real institution admin and applied explicitly to active cases (policy versioning), like in production.
 */
function allowNurseUrgentResolution(string $slug): void
{
    $admin = User::where('email', 'real-admin-'.$slug.'@example.test')->first() ?? realAdmin($slug);
    test()->actingAs($admin)->put(route('admin.settings'), [
        'nursing_verification_required' => true,
        'protocol_assignment_actor' => 'radiologist',
        'physician_review_trigger' => 'any_flag',
        'review_flags' => [],
        'urgent_resolution' => 'nurse_or_radiologist',
    ])->assertSessionHasNoErrors()->assertSessionMissing('error');
}

function act(User $user, ImagingCase $case, string $action, array $data = [])
{
    $case->refresh();
    // A radiologist decision must tick every open finding explicitly (R03). Tests that do not exercise that rule
    // simulate the radiologist ticking all of them; RoleSwitch/Sprint5 tests cover missing / partial / unknown ticks.
    if ($action === 'record_decision' && ! array_key_exists('reviewed_findings', $data)) {
        $data['reviewed_findings'] = app(ClinicalGuard::class)->reviewableFindingIds($case);
    }

    return test()->actingAs($user)->post(route('cases.action', [$case, $action]), $data + ['version' => $case->version]);
}

function staffFacts(User $user, ImagingCase $case, array $items)
{
    $case->refresh();

    return test()->actingAs($user)->post(route('cases.facts', $case), ['version' => $case->version, 'items' => $items]);
}

function patientAnswers(User $user, ImagingCase $case, array $items)
{
    $case->refresh();

    return test()->actingAs($user)->post(route('patient.intake', $case), ['version' => $case->version, 'items' => $items]);
}
