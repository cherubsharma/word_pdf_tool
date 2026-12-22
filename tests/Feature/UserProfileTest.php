<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserProfileTest extends TestCase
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

    private function info(array $over = []): array
    {
        return array_merge(['name' => 'Valid Name', 'email' => 'valid@example.com'], $over);
    }

    private function pw(array $over = []): array
    {
        return array_merge([
            'current_password' => 'Password123!',
            'password' => 'NewPassword456!',
            'password_confirmation' => 'NewPassword456!',
        ], $over);
    }

    // ── Access control ──────────────────────────────────────────────────

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('user.profile.edit'))->assertRedirect(route('login'));
        $this->patch(route('user.profile.update'), [])->assertRedirect(route('login'));
        $this->put(route('user.profile.password'), [])->assertRedirect(route('login'));
    }

    public function test_owner_is_forbidden(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)->get(route('user.profile.edit'))->assertForbidden();
        $this->actingAs($owner)->patch(route('user.profile.update'), $this->info())->assertForbidden();
        $this->actingAs($owner)->put(route('user.profile.password'), $this->pw())->assertForbidden();
    }

    public function test_inactive_user_is_blocked(): void
    {
        $user = $this->makeUser('user', ['is_active' => false]);

        $this->actingAs($user)->get(route('user.profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    // ── Page content ────────────────────────────────────────────────────

    public function test_user_sees_own_details_only(): void
    {
        $user = $this->makeUser('user', ['name' => 'Dana Doe', 'email' => 'dana@example.com']);
        $other = $this->makeUser('user', ['name' => 'Zed Other', 'email' => 'zed@example.com']);
        $user->forceFill(['remember_token' => 'secrettokenvalue123'])->save();

        $response = $this->actingAs($user)->get(route('user.profile.edit'));

        $response->assertOk()
            ->assertSee('My Profile')
            ->assertSee('Personal Information')
            ->assertSee('Change Password')
            ->assertSee('Account Information')
            ->assertSee('Dana Doe')
            ->assertSee('dana@example.com')
            ->assertSee($user->created_at->format('M j, Y'))
            ->assertSee('User')
            ->assertSee('href="' . route('user.conversion-history') . '"', false)
            ->assertDontSee('Zed Other')
            ->assertDontSee('zed@example.com')
            ->assertDontSee($user->password, false)
            ->assertDontSee('secrettokenvalue123');
    }

    public function test_forms_have_csrf_and_method_spoofing(): void
    {
        $user = $this->makeUser();

        $html = $this->actingAs($user)->get(route('user.profile.edit'))->getContent();

        $this->assertSame(2, substr_count($html, 'name="_token"') - substr_count($html, 'action="' . route('logout') . '"'));
        $this->assertStringContainsString('name="_method" value="PATCH"', $html);
        $this->assertStringContainsString('name="_method" value="PUT"', $html);
    }

    public function test_sidebar_links_to_profile_and_marks_active(): void
    {
        $user = $this->makeUser();

        $response = $this->actingAs($user)->get(route('user.profile.edit'));
        $response->assertSee('dash-nav-link is-active" href="' . route('user.profile.edit') . '"', false);

        $dash = $this->actingAs($user)->get(route('user.dashboard'));
        $dash->assertSee('href="' . route('user.profile.edit') . '"', false);
        $dash->assertDontSee('dash-soon');
        $dash->assertDontSee('My Profile (Soon)');
    }

    public function test_owner_sidebar_still_points_to_owner_profile(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)->get(route('owner.dashboard'))
            ->assertOk()
            ->assertSee('href="' . route('owner.profile.edit') . '"', false)
            ->assertDontSee('href="' . route('user.profile.edit') . '"', false);
    }

    // ── Info update ─────────────────────────────────────────────────────

    public function test_user_can_update_name_and_email(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->patch(route('user.profile.update'), $this->info(['name' => 'New Name', 'email' => 'new@example.com']))
            ->assertRedirect(route('user.profile.edit'))
            ->assertSessionHas('status');

        $fresh = $user->fresh();
        $this->assertSame('New Name', $fresh->name);
        $this->assertSame('new@example.com', $fresh->email);
        $this->assertAuthenticatedAs($fresh);
        $this->actingAs($fresh)->get(route('user.dashboard'))->assertOk();
    }

    public function test_name_validation(): void
    {
        $user = $this->makeUser(overrides: ['name' => 'Keep']);

        $this->actingAs($user)->patch(route('user.profile.update'), $this->info(['name' => '']))
            ->assertSessionHasErrors('name');
        $this->actingAs($user)->patch(route('user.profile.update'), $this->info(['name' => str_repeat('a', 256)]))
            ->assertSessionHasErrors('name');
        $this->actingAs($user)->patch(route('user.profile.update'), $this->info(['name' => str_repeat('a', 255)]))
            ->assertSessionHasNoErrors();
    }

    public function test_email_validation(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->patch(route('user.profile.update'), $this->info(['email' => '']))
            ->assertSessionHasErrors('email');
        $this->actingAs($user)->patch(route('user.profile.update'), $this->info(['email' => 'not-an-email']))
            ->assertSessionHasErrors('email');
        $this->actingAs($user)->patch(route('user.profile.update'), $this->info(['email' => str_repeat('a', 252) . '@x.io']))
            ->assertSessionHasErrors('email');
    }

    public function test_email_unique_against_others_but_own_email_allowed(): void
    {
        $user = $this->makeUser('user', ['email' => 'me@example.com']);
        $this->makeUser('user', ['email' => 'taken@example.com']);

        $this->actingAs($user)->patch(route('user.profile.update'), $this->info(['email' => 'taken@example.com']))
            ->assertSessionHasErrors('email');
        $this->assertSame('me@example.com', $user->fresh()->email);

        $this->actingAs($user)->patch(route('user.profile.update'), $this->info(['name' => 'Same Email', 'email' => 'me@example.com']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Same Email', $user->fresh()->name);
    }

    public function test_email_is_trimmed_and_lowercased(): void
    {
        $user = $this->makeUser();
        $this->makeUser('user', ['email' => 'taken@example.com']);

        $this->actingAs($user)->patch(route('user.profile.update'), $this->info(['email' => '  MixedCase@Example.COM  ']))
            ->assertSessionHasNoErrors();
        $this->assertSame('mixedcase@example.com', $user->fresh()->email);

        // Case variant of another user's email is still a collision.
        $this->actingAs($user)->patch(route('user.profile.update'), $this->info(['email' => 'TAKEN@example.com']))
            ->assertSessionHasErrors('email');
    }

    public function test_injected_fields_are_ignored(): void
    {
        $user = $this->makeUser('user', ['is_active' => true]);
        $oldHash = $user->password;
        $oldId = $user->id;
        $verified = $user->email_verified_at;

        $this->actingAs($user)->patch(route('user.profile.update'), $this->info([
            'role' => 'owner',
            'roles' => ['owner'],
            'permissions' => ['manage users'],
            'is_active' => false,
            'password' => 'Hacked12345!',
            'password_confirmation' => 'Hacked12345!',
            'email_verified_at' => '2000-01-01 00:00:00',
            'id' => 9999,
            'user_id' => 9999,
        ]))->assertSessionHasNoErrors();

        $fresh = $user->fresh();
        $this->assertSame($oldId, $fresh->id);
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertSame($oldHash, $fresh->password);
        $this->assertEquals($verified, $fresh->email_verified_at);
        $this->assertTrue($fresh->hasRole('user'));
        $this->assertFalse($fresh->hasRole('owner'));
        $this->assertCount(0, $fresh->getDirectPermissions());
        $this->assertSame('Valid Name', $fresh->name);
    }

    public function test_id_tampering_never_affects_other_users(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser('user', ['name' => 'Other', 'email' => 'other@example.com']);
        $otherHash = $other->password;

        $this->actingAs($user)->patch(route('user.profile.update') . '?user_id=' . $other->id . '&id=' . $other->id,
            $this->info(['user_id' => $other->id, 'id' => $other->id]))->assertSessionHasNoErrors();
        $this->actingAs($user)->put(route('user.profile.password') . '?user_id=' . $other->id,
            $this->pw(['user_id' => $other->id]))->assertSessionHasNoErrors();
        $this->actingAs($user)->get(route('user.profile.edit') . '?user_id=' . $other->id)
            ->assertDontSee('other@example.com');

        $o = $other->fresh();
        $this->assertSame('Other', $o->name);
        $this->assertSame('other@example.com', $o->email);
        $this->assertSame($otherHash, $o->password);
        $this->assertSame('Valid Name', $user->fresh()->name);
    }

    // ── Password ────────────────────────────────────────────────────────

    public function test_password_change_succeeds_and_keeps_user_logged_in(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->put(route('user.profile.password'), $this->pw())
            ->assertRedirect(route('user.profile.edit'))
            ->assertSessionHas('password_status');

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('NewPassword456!', $fresh->password));
        $this->assertFalse(Hash::check('Password123!', $fresh->password));
        $this->assertNotSame('NewPassword456!', $fresh->password);
        $this->assertAuthenticatedAs($fresh);
        $this->get(route('user.dashboard'))->assertOk();
    }

    public function test_wrong_current_password_rejected(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->put(route('user.profile.password'), $this->pw(['current_password' => 'Wrong12345!']))
            ->assertSessionHasErrors('current_password');
        $this->assertTrue(Hash::check('Password123!', $user->fresh()->password));
    }

    public function test_mismatched_confirmation_rejected(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->put(route('user.profile.password'), $this->pw(['password_confirmation' => 'Different789!']))
            ->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('Password123!', $user->fresh()->password));
    }

    public function test_weak_password_rejected(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->put(route('user.profile.password'), $this->pw(['password' => 'short', 'password_confirmation' => 'short']))
            ->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('Password123!', $user->fresh()->password));
    }

    public function test_password_values_not_rendered_back(): void
    {
        $user = $this->makeUser();

        $response = $this->actingAs($user)->from(route('user.profile.edit'))
            ->put(route('user.profile.password'), $this->pw(['password_confirmation' => 'Different789!']));
        $response->assertSessionHasErrors('password');

        $html = $this->followingRedirects()->actingAs($user)->get(route('user.profile.edit'))->getContent();
        $this->assertStringNotContainsString('NewPassword456!', $html);
        $this->assertStringNotContainsString('Password123!', $html);
        $this->assertStringContainsString('autocomplete="current-password"', $html);
        $this->assertStringContainsString('autocomplete="new-password"', $html);
    }

    public function test_forms_do_not_cross_update(): void
    {
        $user = $this->makeUser('user', ['name' => 'Keep', 'email' => 'keep@example.com']);
        $hash = $user->password;

        // Info form cannot change the password.
        $this->actingAs($user)->patch(route('user.profile.update'), $this->info(['password' => 'Hacked12345!']));
        $this->assertSame($hash, $user->fresh()->password);

        // Password form cannot change name/email.
        $this->actingAs($user)->put(route('user.profile.password'), $this->pw(['name' => 'Hax', 'email' => 'hax@example.com']));
        $fresh = $user->fresh();
        $this->assertSame('Valid Name', $fresh->name);
        $this->assertSame('valid@example.com', $fresh->email);
        $this->assertTrue(Hash::check('NewPassword456!', $fresh->password));
    }

    public function test_errors_show_in_correct_card(): void
    {
        $user = $this->makeUser();

        $html = $this->followingRedirects()->actingAs($user)->from(route('user.profile.edit'))
            ->patch(route('user.profile.update'), $this->info(['name' => '']))->getContent();
        $this->assertGreaterThan(strpos($html, 'id="profile-form"'), strpos($html, 'The name field is required.'));
        $this->assertLessThan(strpos($html, 'id="password-form"'), strpos($html, 'The name field is required.'));

        $html = $this->followingRedirects()->actingAs($user)->from(route('user.profile.edit'))
            ->put(route('user.profile.password'), $this->pw(['current_password' => 'Wrong12345!']))->getContent();
        $this->assertGreaterThan(strpos($html, 'id="password-form"'), strpos($html, 'Your current password is incorrect.'));
    }
}