<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Roles/permissions must exist for assignRole('user') to work.
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $this->get('/register')->assertOk();
    }

    public function test_new_user_can_register_and_is_assigned_only_the_user_role(): void
    {
        $response = $this->post('/register', [
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $this->assertAuthenticated();
        $response->assertredirect(route('user.dashboard'));

        $user = User::where('email', 'jane@example.com')->first();
        $this->assertNotNull($user);
        $this->assertTrue($user->hasRole('user'));
        $this->assertFalse($user->hasRole('owner'));
        // Exactly one role, and it is "user".
        $this->assertSame(['user'], $user->getRoleNames()->all());
    }

    public function test_password_is_hashed_not_stored_in_plain_text(): void
    {
        $this->post('/register', [
            'name' => 'Hash Check',
            'email' => 'hash@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $user = User::where('email', 'hash@example.com')->first();
        $this->assertNotNull($user);
        $this->assertNotSame('Password123!', $user->password);
        $this->assertTrue(password_get_info($user->password)['algo'] !== null);
    }

    public function test_registration_rejects_duplicate_email(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $response = $this->from('/register')->post('/register', [
            'name' => 'Dup User',
            'email' => 'taken@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response->assertredirect('/register');
        $response->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame(1, User::where('email', 'taken@example.com')->count());
    }

    public function test_registration_requires_matching_password_confirmation(): void
    {
        $response = $this->from('/register')->post('/register', [
            'name' => 'Mismatch',
            'email' => 'mismatch@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Different123!',
        ]);

        $response->assertSessionHasErrors('password');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'mismatch@example.com']);
    }

    public function test_visitor_cannot_escalate_to_owner_via_request_fields(): void
    {
        // Attacker crafts extra fields trying to grant themselves privileges.
        $this->post('/register', [
            'name' => 'Sneaky',
            'email' => 'sneaky@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'owner',
            'roles' => ['owner'],
            'permission' => 'manage-users',
            'is_admin' => 1,
        ]);

        $user = User::where('email', 'sneaky@example.com')->first();
        $this->assertNotNull($user);
        // Despite the injected fields, the account is only a "user".
        $this->assertTrue($user->hasRole('user'));
        $this->assertFalse($user->hasRole('owner'));
        $this->assertSame(['user'], $user->getRoleNames()->all());
    }
}
