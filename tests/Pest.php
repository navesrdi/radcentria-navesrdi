<?php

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

pest()->extend(Tests\TestCase::class)
    ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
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
    test()->seed(Database\Seeders\DemoSeeder::class);
}

function demoUser(string $slug, string $role): App\Models\User
{
    return App\Models\User::whereHas('institution', fn ($q) => $q->where('slug', $slug))
        ->where('role', $role)->where('is_demo', true)->orderBy('id')->firstOrFail();
}

function scenarioCase(string $slug, string $scenario): App\Models\ImagingCase
{
    return App\Models\ImagingCase::whereHas('institution', fn ($q) => $q->where('slug', $slug))
        ->where('scenario', $scenario)->orderBy('id')->firstOrFail();
}

function act(App\Models\User $user, App\Models\ImagingCase $case, string $action, array $data = [])
{
    $case->refresh();

    return test()->actingAs($user)->post(route('cases.action', [$case, $action]), $data + ['version' => $case->version]);
}

function staffFacts(App\Models\User $user, App\Models\ImagingCase $case, array $items)
{
    $case->refresh();

    return test()->actingAs($user)->post(route('cases.facts', $case), ['version' => $case->version, 'items' => $items]);
}

function patientAnswers(App\Models\User $user, App\Models\ImagingCase $case, array $items)
{
    $case->refresh();

    return test()->actingAs($user)->post(route('patient.intake', $case), ['version' => $case->version, 'items' => $items]);
}
