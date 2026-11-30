<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_authenticated_users_are_routed_to_their_role_home()
    {
        $this->actingAs(User::factory()->create());
        $this->get('/dashboard')->assertRedirect(route('patient.home'));

        $this->actingAs(User::factory()->role(\App\Enums\Role::Admin)->create());
        $this->get('/dashboard')->assertRedirect(route('admin.index'));
    }
}
