<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RouteAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_guest_is_redirected_from_authenticated_only_home(): void
    {
        $this->get('/home')->assertRedirect(route('login'));
    }

    public function test_authenticated_user_is_redirected_away_from_guest_only_pages(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        $this->actingAs($user)->get('/login')->assertRedirect();
        $this->actingAs($user)->get('/register')->assertRedirect();
    }

    public function test_home_landing_dispatches_authenticated_user_to_their_dashboard(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');

        // /home is now a role dispatcher, not a rendered page.
        $this->actingAs($user)->get('/home')->assertRedirect(route('user.dashboard'));
        $this->actingAs($user)->get(route('user.dashboard'))->assertOk();
    }

    public function test_converter_homepage_remains_public(): void
    {
        // The existing converter homepage must still be reachable by guests.
        $this->get('/')->assertOk();
    }
}
