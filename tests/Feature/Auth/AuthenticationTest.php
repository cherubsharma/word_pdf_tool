<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeUser(string $role = 'user', array $overrides = []): User
    {
        $user = User::factory()->create(array_merge([
            'password' => Hash::make('Password123!'),
        ], $overrides));
        $user->assignRole($role);

        return $user;
    }

    public function test_login_screen_can_be_rendered(): void
    {
        $this->get('/login')->assertOk();
    }

    public function test_login_screen_renders_accessible_password_toggle(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('class="password-toggle" type="button"', false)
            ->assertSee('aria-label="Show password"', false)
            ->assertSee('aria-pressed="false"', false)
            ->assertSee('id="password" name="password" type="password"', false)
            ->assertSee('autocomplete="current-password"', false)
            ->assertSee('name="_token"', false);
    }

    public function test_user_can_login_with_valid_credentials(): void
    {
        $user = $this->makeUser('user', ['email' => 'login@example.com']);

        $response = $this->post('/login', [
            'email' => 'login@example.com',
            'password' => 'Password123!',
        ]);

        $this->assertAuthenticatedAs($user);
        $response->assertRedirect(route('user.dashboard'));
    }

    public function test_login_is_rejected_with_invalid_password(): void
    {
        $this->makeUser('user', ['email' => 'login2@example.com']);

        $response = $this->from('/login')->post('/login', [
            'email' => 'login2@example.com',
            'password' => 'WrongPassword!',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_login_error_message_is_generic_and_does_not_reveal_email_existence(): void
    {
        // Non-existent account should produce the SAME generic message.
        $response = $this->from('/login')->post('/login', [
            'email' => 'nobody@example.com',
            'password' => 'whatever',
        ]);

        $response->assertSessionHasErrors([
            'email' => 'These credentials do not match our records.',
        ]);
        $this->assertGuest();
    }

    public function test_owner_logging_in_is_redirected_to_owner_dashboard(): void
    {
        $owner = $this->makeUser('owner', ['email' => 'owner@example.com']);

        $response = $this->post('/login', [
            'email' => 'owner@example.com',
            'password' => 'Password123!',
        ]);

        $this->assertAuthenticatedAs($owner);
        $response->assertRedirect(route('owner.dashboard'));
    }

    public function test_authenticated_user_can_logout_and_session_is_invalidated(): void
    {
        $user = $this->makeUser('user');

        $this->actingAs($user)->post('/logout')->assertRedirect('/');

        $this->assertGuest();
    }

    public function test_login_is_rate_limited_after_too_many_attempts(): void
    {
        $this->makeUser('user', ['email' => 'throttle@example.com']);

        // 5 allowed attempts, the 6th should be locked out.
        for ($i = 0; $i < 5; $i++) {
            $this->from('/login')->post('/login', [
                'email' => 'throttle@example.com',
                'password' => 'WrongPassword!',
            ]);
        }

        $response = $this->from('/login')->post('/login', [
            'email' => 'throttle@example.com',
            'password' => 'WrongPassword!',
        ]);

        $response->assertSessionHasErrors('email');
        $errors = session('errors')->get('email');
        $this->assertStringContainsString('Too many login attempts', $errors[0]);
    }
}
