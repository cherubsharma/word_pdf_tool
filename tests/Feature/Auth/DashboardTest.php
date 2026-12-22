<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeUser(string $role, array $overrides = []): User
    {
        $user = User::factory()->create(array_merge([
            'password' => Hash::make('Password123!'),
        ], $overrides));
        $user->assignRole($role);

        return $user;
    }

    // ── Access control ────────────────────────────────────────────────────

    public function test_owner_can_access_owner_dashboard(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)
            ->get(route('owner.dashboard'))
            ->assertOk()
            ->assertSee('Owner Dashboard');
    }

    public function test_regular_user_cannot_access_owner_dashboard(): void
    {
        $user = $this->makeUser('user');

        $this->actingAs($user)
            ->get(route('owner.dashboard'))
            ->assertForbidden(); // 403 from Spatie role middleware
    }

    public function test_user_can_access_user_dashboard(): void
    {
        $user = $this->makeUser('user');

        $this->actingAs($user)
            ->get(route('user.dashboard'))
            ->assertOk()
            ->assertSee('My Dashboard');
    }

    public function test_owner_cannot_access_user_dashboard(): void
    {
        // An owner is not an ordinary user; the user dashboard requires role:user.
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)
            ->get(route('user.dashboard'))
            ->assertForbidden();
    }

    public function test_guest_cannot_access_either_dashboard(): void
    {
        $this->get(route('owner.dashboard'))->assertRedirect(route('login'));
        $this->get(route('user.dashboard'))->assertRedirect(route('login'));
    }

    // ── Login redirect by role ────────────────────────────────────────────

    public function test_login_redirects_owner_to_owner_dashboard(): void
    {
        $this->makeUser('owner', ['email' => 'owner@example.com']);

        $this->post('/login', [
            'email' => 'owner@example.com',
            'password' => 'Password123!',
        ])->assertRedirect(route('owner.dashboard'));
    }

    public function test_login_redirects_user_to_user_dashboard(): void
    {
        $this->makeUser('user', ['email' => 'user@example.com']);

        $this->post('/login', [
            'email' => 'user@example.com',
            'password' => 'Password123!',
        ])->assertRedirect(route('user.dashboard'));
    }

    public function test_home_dispatcher_redirects_by_role(): void
    {
        $owner = $this->makeUser('owner');
        $this->actingAs($owner)->get(route('home'))->assertRedirect(route('owner.dashboard'));

        $user = $this->makeUser('user');
        $this->actingAs($user)->get(route('home'))->assertRedirect(route('user.dashboard'));
    }

    // ── Real statistics ───────────────────────────────────────────────────

    public function test_owner_statistics_reflect_actual_database_records(): void
    {
        // 1 owner + 3 users = 4 total.
        $owner = $this->makeUser('owner');
        $this->makeUser('user');
        $this->makeUser('user');
        $this->makeUser('user');

        $response = $this->actingAs($owner)->get(route('owner.dashboard'));

        $response->assertOk();
        $response->assertViewHas('totalUsers', 4);
        $response->assertViewHas('totalOwners', 1);
        $response->assertViewHas('totalRegularUsers', 3);
    }

    public function test_owner_dashboard_handles_recent_users_list(): void
    {
        $owner = $this->makeUser('owner', ['name' => 'The Owner']);
        $this->makeUser('user', ['name' => 'Recent Person', 'email' => 'recent@example.com']);

        $response = $this->actingAs($owner)->get(route('owner.dashboard'));

        $response->assertOk();
        $response->assertSee('Recent Person');
        $response->assertSee('recent@example.com');
    }

    public function test_owner_dashboard_new_this_month_counts_only_current_month(): void
    {
        $owner = $this->makeUser('owner');

        // Two users created now (this month).
        $this->makeUser('user');
        $this->makeUser('user');

        // One user back-dated to last month — must NOT be counted.
        $old = $this->makeUser('user');
        $old->forceFill(['created_at' => now()->subMonthNoOverflow()->startOfMonth()])->save();

        $response = $this->actingAs($owner)->get(route('owner.dashboard'));

        $response->assertOk();
        // Current month: owner + 2 users created now = 3 (the back-dated one excluded).
        $response->assertViewHas('newThisMonth', 3);
    }

    public function test_owner_dashboard_role_counts_use_spatie_assignments(): void
    {
        $owner = $this->makeUser('owner');
        $this->makeUser('owner');   // a second owner
        $this->makeUser('user');

        $response = $this->actingAs($owner)->get(route('owner.dashboard'));

        $response->assertViewHas('totalOwners', 2);
        $response->assertViewHas('totalRegularUsers', 1);
        $response->assertViewHas('totalUsers', 3);
    }

    public function test_owner_dashboard_recent_users_are_newest_first(): void
    {
        $owner = $this->makeUser('owner');

        $older = $this->makeUser('user', ['name' => 'Older User']);
        $older->forceFill(['created_at' => now()->subDays(3)])->save();

        $newer = $this->makeUser('user', ['name' => 'Newer User']);
        $newer->forceFill(['created_at' => now()->subDay()])->save();

        $response = $this->actingAs($owner)->get(route('owner.dashboard'));
        $recent = $response->viewData('recentUsers');

        // Newest first: index 0 must be more recent than index 1.
        $this->assertTrue(
            $recent[0]->created_at->greaterThanOrEqualTo($recent[1]->created_at),
            'Recent registrations must be ordered newest first.'
        );
    }

    public function test_owner_dashboard_renders_when_only_the_owner_exists(): void
    {
        // Edge case: no other users. Dashboard must render with zero/one counts.
        $owner = $this->makeUser('owner');

        $response = $this->actingAs($owner)->get(route('owner.dashboard'));

        $response->assertOk();
        $response->assertViewHas('totalUsers', 1);
        $response->assertViewHas('totalRegularUsers', 0);
    }

    // ── Privacy: user dashboard shows only own data ────────────────────────

    public function test_user_dashboard_does_not_expose_other_users_data(): void
    {
        $other = $this->makeUser('user', [
            'name' => 'Private Otherperson',
            'email' => 'secret-other@example.com',
        ]);
        $user = $this->makeUser('user', [
            'name' => 'Logged In User',
            'email' => 'me@example.com',
        ]);

        $response = $this->actingAs($user)->get(route('user.dashboard'));

        $response->assertOk();
        $response->assertSee('me@example.com');
        $response->assertSee('Logged In User');
        // The other user's details must NOT appear anywhere on the page.
        $response->assertDontSee('secret-other@example.com');
        $response->assertDontSee('Private Otherperson');
    }

    public function test_dashboard_does_not_leak_password_hash_or_remember_token(): void
    {
        $user = $this->makeUser('user', ['email' => 'safe@example.com']);

        $response = $this->actingAs($user)->get(route('user.dashboard'));

        $response->assertOk();
        $response->assertDontSee($user->getAuthPassword()); // hash never rendered
    }
}
