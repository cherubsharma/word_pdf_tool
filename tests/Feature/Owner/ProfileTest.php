<?php

namespace Tests\Feature\Owner;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProfileTest extends TestCase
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

    // ── Access control ──────────────────────────────────────────────────

    public function test_owner_can_view_profile(): void
    {
        $owner = $this->makeUser('owner', ['name' => 'The Owner', 'email' => 'owner@example.com']);

        $this->actingAs($owner)
            ->get(route('owner.profile.edit'))
            ->assertOk()
            ->assertSee('My Profile')
            ->assertSee('The Owner')
            ->assertSee('owner@example.com');
    }

    public function test_regular_user_cannot_access_owner_profile(): void
    {
        $user = $this->makeUser('user');

        $this->actingAs($user)->get(route('owner.profile.edit'))->assertForbidden();
        $this->actingAs($user)->patch(route('owner.profile.update'), [])->assertForbidden();
        $this->actingAs($user)->put(route('owner.profile.password'), [])->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('owner.profile.edit'))->assertRedirect(route('login'));
        $this->patch(route('owner.profile.update'), [])->assertRedirect(route('login'));
        $this->put(route('owner.profile.password'), [])->assertRedirect(route('login'));
    }

    // ── Profile information ───────────────────────────────────────────────

    public function test_owner_can_update_name(): void
    {
        $owner = $this->makeUser('owner', ['name' => 'Old Name', 'email' => 'owner@example.com']);

        $response = $this->actingAs($owner)->patch(route('owner.profile.update'), [
            'name' => 'New Owner Name',
            'email' => 'owner@example.com',
        ]);

        $response->assertRedirect(route('owner.profile.edit'));
        $response->assertSessionHas('status');
        $this->assertSame('New Owner Name', $owner->fresh()->name);
    }

    public function test_owner_can_update_email(): void
    {
        $owner = $this->makeUser('owner', ['email' => 'old@example.com']);

        $this->actingAs($owner)->patch(route('owner.profile.update'), [
            'name' => $owner->name,
            'email' => 'new@example.com',
        ])->assertRedirect(route('owner.profile.edit'));

        $this->assertSame('new@example.com', $owner->fresh()->email);
    }

    public function test_duplicate_email_is_rejected(): void
    {
        $this->makeUser('user', ['email' => 'taken@example.com']);
        $owner = $this->makeUser('owner', ['email' => 'owner@example.com']);

        $response = $this->actingAs($owner)->from(route('owner.profile.edit'))
            ->patch(route('owner.profile.update'), [
                'name' => $owner->name,
                'email' => 'taken@example.com',
            ]);

        $response->assertSessionHasErrors('email');
        $this->assertSame('owner@example.com', $owner->fresh()->email);
    }

    public function test_current_email_can_remain_unchanged(): void
    {
        $owner = $this->makeUser('owner', ['email' => 'owner@example.com']);

        $response = $this->actingAs($owner)->patch(route('owner.profile.update'), [
            'name' => 'Renamed Owner',
            'email' => 'owner@example.com', // unchanged — must be allowed
        ]);

        $response->assertRedirect(route('owner.profile.edit'));
        $response->assertSessionHasNoErrors();
        $this->assertSame('Renamed Owner', $owner->fresh()->name);
    }

    public function test_invalid_profile_data_is_rejected(): void
    {
        $owner = $this->makeUser('owner');

        $response = $this->actingAs($owner)->from(route('owner.profile.edit'))
            ->patch(route('owner.profile.update'), [
                'name' => '',
                'email' => 'not-an-email',
            ]);

        $response->assertSessionHasErrors(['name', 'email']);
    }

    public function test_role_and_permissions_cannot_be_changed_through_profile_form(): void
    {
        $owner = $this->makeUser('owner', ['email' => 'owner@example.com']);

        $this->actingAs($owner)->patch(route('owner.profile.update'), [
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'role' => 'user',          // injected — must be ignored
            'roles' => ['user'],
            'is_active' => false,
            'id' => 9999,
        ]);

        $fresh = $owner->fresh();
        $this->assertTrue($fresh->hasRole('owner'));
        $this->assertFalse($fresh->hasRole('user'));
        $this->assertTrue($fresh->is_active);
        $this->assertSame($owner->id, $fresh->id);
    }

    // ── Change password ───────────────────────────────────────────────────

    public function test_incorrect_current_password_is_rejected(): void
    {
        $owner = $this->makeUser('owner'); // password = Password123!
        $originalHash = $owner->password;

        $response = $this->actingAs($owner)->from(route('owner.profile.edit'))
            ->put(route('owner.profile.password'), [
                'current_password' => 'WrongCurrent!',
                'password' => 'BrandNewPass456!',
                'password_confirmation' => 'BrandNewPass456!',
            ]);

        $response->assertSessionHasErrors('current_password');
        $this->assertSame($originalHash, $owner->fresh()->password);
    }

    public function test_new_password_and_confirmation_must_match(): void
    {
        $owner = $this->makeUser('owner');

        $response = $this->actingAs($owner)->from(route('owner.profile.edit'))
            ->put(route('owner.profile.password'), [
                'current_password' => 'Password123!',
                'password' => 'BrandNewPass456!',
                'password_confirmation' => 'Mismatch!',
            ]);

        $response->assertSessionHasErrors('password');
    }

    public function test_password_is_stored_hashed_and_owner_can_login_with_it(): void
    {
        $owner = $this->makeUser('owner', ['email' => 'owner@example.com']);

        $this->actingAs($owner)->put(route('owner.profile.password'), [
            'current_password' => 'Password123!',
            'password' => 'BrandNewPass456!',
            'password_confirmation' => 'BrandNewPass456!',
        ])->assertRedirect(route('owner.profile.edit'));

        $fresh = $owner->fresh();
        // Stored hashed, not plaintext, and verifiable.
        $this->assertNotSame('BrandNewPass456!', $fresh->password);
        $this->assertTrue(Hash::check('BrandNewPass456!', $fresh->password));

        // The new password works for a fresh login.
        auth()->logout();
        $this->post('/login', [
            'email' => 'owner@example.com',
            'password' => 'BrandNewPass456!',
        ])->assertRedirect(route('owner.dashboard'));
        $this->assertAuthenticatedAs($fresh);
    }

    public function test_owner_stays_logged_in_after_password_change(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)->put(route('owner.profile.password'), [
            'current_password' => 'Password123!',
            'password' => 'BrandNewPass456!',
            'password_confirmation' => 'BrandNewPass456!',
        ]);

        // Still authenticated (not unexpectedly logged out).
        $this->assertAuthenticatedAs($owner->fresh());
    }
}
