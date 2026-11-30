<?php

use App\Enums\Role;
use App\Models\Institution;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    config(['radcentria.demo_mode' => true]);
});

it('shows the landing page with the disclaimer banner and both institutions', function () {
    $this->seed(DemoSeeder::class);

    $this->get('/')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('welcome')
            ->where('banner', 'RSNA Hackathon prototype • Synthetic data only • Not for clinical use.')
            ->where('demoMode', true)
            ->has('institutions', 2)
            ->has('institutions.0.users', 5)
            ->has('institutions.1.users', 5)
        );
});

it('logs in as a demo user with a real server-side session', function () {
    $this->seed(DemoSeeder::class);
    $nurse = User::where('role', Role::Nurse)->firstOrFail();

    $this->post(route('demo.enter', $nurse))->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($nurse);
    $this->get(route('dashboard'))->assertRedirect(route('worklist'));
    $this->get(route('worklist'))->assertOk()->assertInertia(fn ($page) => $page->component('staff/worklist')->has('queue'));
});

it('refuses demo entry for non-demo users', function () {
    $user = User::factory()->role(Role::Radiologist)->create();

    $this->post(route('demo.enter', $user))->assertNotFound();
    $this->assertGuest();
});

it('refuses demo entry when demo mode is off and hides demo users', function () {
    $this->seed(DemoSeeder::class);
    config(['radcentria.demo_mode' => false]);
    $user = User::where('is_demo', true)->firstOrFail();

    $this->post(route('demo.enter', $user))->assertNotFound();
    $this->assertGuest();

    $this->get('/')->assertOk()->assertInertia(fn ($page) => $page->where('institutions', []));
});

it('does not expose public registration', function () {
    $this->get('/register')->assertNotFound();
});

it('enforces roles on the server', function () {
    Route::middleware(['web', 'auth', 'role:radiologist'])->get('/_test/radiologist-only', fn () => 'ok');

    $nurse = User::factory()->role(Role::Nurse)->create();
    $radiologist = User::factory()->role(Role::Radiologist)->create();

    $this->actingAs($nurse)->get('/_test/radiologist-only')->assertForbidden();
    $this->actingAs($radiologist)->get('/_test/radiologist-only')->assertOk();
});

it('seeds one institution per workflow preset', function () {
    $this->seed(DemoSeeder::class);

    expect(Institution::pluck('preset')->map->value->sort()->values()->all())
        ->toBe(['physician_first', 'standing_protocol']);
});
