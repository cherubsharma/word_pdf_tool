<?php

namespace Tests\Feature\Owner;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserManagementTest extends TestCase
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

    public function test_owner_can_view_user_list(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)
            ->get(route('owner.users.index'))
            ->assertOk()
            ->assertSee('User Management');
    }

    public function test_regular_user_cannot_view_user_list(): void
    {
        $user = $this->makeUser('user');

        $this->actingAs($user)
            ->get(route('owner.users.index'))
            ->assertForbidden();
    }

    public function test_guest_is_redirected_to_login_from_user_list(): void
    {
        $this->get(route('owner.users.index'))
            ->assertRedirect(route('login'));
    }

    // ── Search ──────────────────────────────────────────────────────────

    public function test_search_matches_by_name(): void
    {
        $owner = $this->makeUser('owner', ['name' => 'Owner Person', 'email' => 'owner@example.com']);
        $this->makeUser('user', ['name' => 'Alice Wonder', 'email' => 'alice@example.com']);
        $this->makeUser('user', ['name' => 'Bob Builder', 'email' => 'bob@example.com']);

        $response = $this->actingAs($owner)->get(route('owner.users.index', ['q' => 'Alice']));

        $response->assertOk();
        $response->assertSee('alice@example.com');
        $response->assertDontSee('bob@example.com');
    }

    public function test_search_matches_by_email(): void
    {
        $owner = $this->makeUser('owner', ['name' => 'Owner Person', 'email' => 'owner@example.com']);
        $this->makeUser('user', ['name' => 'Alice Wonder', 'email' => 'alice@example.com']);
        $this->makeUser('user', ['name' => 'Bob Builder', 'email' => 'bob@example.com']);

        $response = $this->actingAs($owner)->get(route('owner.users.index', ['q' => 'bob@example.com']));

        $response->assertOk();
        $response->assertSee('Bob Builder');
        $response->assertDontSee('alice@example.com');
    }

    public function test_pagination_preserves_search_term(): void
    {
        $owner = $this->makeUser('owner');

        // Create 20 users all matching "Searchable" so the result spans pages.
        for ($i = 0; $i < 20; $i++) {
            $this->makeUser('user', [
                'name'  => "Searchable User {$i}",
                'email' => "searchable{$i}@example.com",
            ]);
        }

        $response = $this->actingAs($owner)->get(route('owner.users.index', ['q' => 'Searchable']));

        $response->assertOk();
        // The paginator links must carry the search term across pages.
        $response->assertSee('q=Searchable', false);
    }

    // ── Details ─────────────────────────────────────────────────────────

    public function test_show_page_displays_details_without_password_hash(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['name' => 'Target Person', 'email' => 'target@example.com']);

        $response = $this->actingAs($owner)->get(route('owner.users.show', $target));

        $response->assertOk();
        $response->assertSee('Target Person');
        $response->assertSee('target@example.com');
        $response->assertSee('User'); // role label
        $response->assertDontSee($target->getAuthPassword()); // password hash never rendered
    }

    // ── Default active state ──────────────────────────────────────────────

    public function test_new_registration_is_active_by_default(): void
    {
        $this->post('/register', [
            'name' => 'Fresh User',
            'email' => 'fresh@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $user = User::where('email', 'fresh@example.com')->first();
        $this->assertNotNull($user);
        $this->assertTrue($user->is_active);
    }

    public function test_factory_user_is_active_by_default(): void
    {
        $user = User::factory()->create();

        $this->assertTrue($user->is_active);
    }

    // ── Deactivated login ─────────────────────────────────────────────────

    public function test_deactivated_user_cannot_log_in(): void
    {
        $user = $this->makeUser('user', ['email' => 'inactive@example.com']);
        $user->forceFill(['is_active' => false])->save();

        $response = $this->from('/login')->post('/login', [
            'email' => 'inactive@example.com',
            'password' => 'Password123!',
        ]);

        $this->assertGuest();
        $response->assertSessionHasErrors([
            'email' => 'This account has been deactivated. Please contact an administrator.',
        ]);
    }

    public function test_mid_session_deactivation_logs_user_out_on_next_request(): void
    {
        $user = $this->makeUser('user');

        // Authenticated and active: dashboard reachable.
        $this->actingAs($user)->get(route('user.dashboard'))->assertOk();

        // Deactivate in the database, then hit an authenticated route again.
        $user->forceFill(['is_active' => false])->save();

        $this->actingAs($user)
            ->get(route('user.dashboard'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    // ── Activate / deactivate ─────────────────────────────────────────────

    public function test_owner_can_deactivate_then_activate_an_eligible_user(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user');

        $this->actingAs($owner)
            ->patch(route('owner.users.status', $target))
            ->assertRedirect(route('owner.users.index'));
        $this->assertFalse($target->fresh()->is_active);

        $this->actingAs($owner)
            ->patch(route('owner.users.status', $target))
            ->assertRedirect(route('owner.users.index'));
        $this->assertTrue($target->fresh()->is_active);
    }

    public function test_owner_cannot_deactivate_self(): void
    {
        // A second owner so the "last active owner" rule is not what blocks us.
        $this->makeUser('owner');
        $owner = $this->makeUser('owner');

        $response = $this->actingAs($owner)->patch(route('owner.users.status', $owner));

        $response->assertSessionHas('error');
        $this->assertTrue($owner->fresh()->is_active);
    }

    public function test_last_active_owner_cannot_be_deactivated(): void
    {
        // Single owner, acting on themselves: the guard chain keeps at least
        // one active owner. (With one owner the actor is that owner, so the
        // self-guard also protects this; either way the owner stays active.)
        $owner = $this->makeUser('owner');

        $response = $this->actingAs($owner)->patch(route('owner.users.status', $owner));

        $response->assertSessionHas('error');
        $this->assertTrue($owner->fresh()->is_active);
        $this->assertSame(1, User::role('owner')->where('is_active', true)->count());
    }

    public function test_owner_can_deactivate_another_owner_when_more_than_one_active_owner(): void
    {
        // With two active owners, an owner may deactivate a non-self owner; the
        // last-active-owner guard does not fire.
        $actor = $this->makeUser('owner');
        $peer = $this->makeUser('owner');

        $response = $this->actingAs($actor)->patch(route('owner.users.status', $peer));

        $response->assertRedirect(route('owner.users.index'));
        $this->assertFalse($peer->fresh()->is_active);
        $this->assertTrue($actor->fresh()->is_active);
    }

    // ── Delete ────────────────────────────────────────────────────────────

    public function test_owner_cannot_delete_self(): void
    {
        $this->makeUser('owner'); // a second owner so last-owner rule isn't the blocker
        $owner = $this->makeUser('owner');

        $response = $this->actingAs($owner)->delete(route('owner.users.destroy', $owner));

        $response->assertSessionHas('error');
        $this->assertNotNull(User::find($owner->id));
    }

    public function test_last_owner_cannot_be_deleted(): void
    {
        // Only a single owner exists. Attempting to delete that owner is
        // blocked. (With a single owner the actor IS that owner, so the
        // self-deletion guard also protects this path; both guards keep the
        // last owner account intact.)
        $owner = $this->makeUser('owner');

        $response = $this->actingAs($owner)->delete(route('owner.users.destroy', $owner));

        $response->assertSessionHas('error');
        $this->assertNotNull(User::find($owner->id));
        $this->assertSame(1, User::role('owner')->count());
    }

    public function test_owner_can_delete_another_owner_when_more_than_one_exists(): void
    {
        // When more than one owner exists, deleting a non-self owner is allowed
        // and the last-owner guard does not fire.
        $actor = $this->makeUser('owner');
        $peer = $this->makeUser('owner');

        $response = $this->actingAs($actor)->delete(route('owner.users.destroy', $peer));

        $response->assertSessionHas('success');
        $this->assertNull(User::find($peer->id));
        $this->assertNotNull(User::find($actor->id));
    }

    // ── HTTP method / authorization guards ────────────────────────────────

    public function test_get_to_status_url_is_not_a_state_change(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user');

        // There is no GET route for status; Laravel returns 405 Method Not Allowed.
        $this->actingAs($owner)
            ->get("/owner/users/{$target->id}/status")
            ->assertStatus(405);

        $this->assertTrue($target->fresh()->is_active);
    }

    public function test_get_to_destroy_url_resolves_to_show_not_delete(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user');

        // GET /owner/users/{user} is the show route, never a delete.
        $this->actingAs($owner)
            ->get("/owner/users/{$target->id}")
            ->assertOk();

        $this->assertNotNull(User::find($target->id));
    }

    public function test_status_is_forbidden_for_regular_user(): void
    {
        $user = $this->makeUser('user');
        $target = $this->makeUser('user');

        $this->actingAs($user)
            ->patch(route('owner.users.status', $target))
            ->assertForbidden();

        $this->assertTrue($target->fresh()->is_active);
    }

    public function test_status_redirects_guest_to_login(): void
    {
        $target = $this->makeUser('user');

        $this->patch(route('owner.users.status', $target))
            ->assertRedirect(route('login'));

        $this->assertTrue($target->fresh()->is_active);
    }

    public function test_destroy_is_forbidden_for_regular_user(): void
    {
        $user = $this->makeUser('user');
        $target = $this->makeUser('user');

        $this->actingAs($user)
            ->delete(route('owner.users.destroy', $target))
            ->assertForbidden();

        $this->assertNotNull(User::find($target->id));
    }

    public function test_destroy_redirects_guest_to_login(): void
    {
        $target = $this->makeUser('user');

        $this->delete(route('owner.users.destroy', $target))
            ->assertRedirect(route('login'));

        $this->assertNotNull(User::find($target->id));
    }

    // ── Create ──────────────────────────────────────────────────────────

    public function test_owner_can_open_create_form(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)
            ->get(route('owner.users.create'))
            ->assertOk()
            ->assertSee('Create User');
    }

    public function test_owner_can_create_a_normal_user(): void
    {
        $owner = $this->makeUser('owner');

        $response = $this->actingAs($owner)->post(route('owner.users.store'), [
            'name' => 'Created Person',
            'email' => 'created@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response->assertRedirect(route('owner.users.index'));
        $response->assertSessionHas('success');

        $created = User::where('email', 'created@example.com')->first();
        $this->assertNotNull($created);
        $this->assertTrue($created->hasRole('user'));
        $this->assertFalse($created->hasRole('owner'));
        $this->assertSame(['user'], $created->getRoleNames()->all());
        // Active by default (DB default).
        $this->assertTrue($created->is_active);
        // Password hashed, verifiable.
        $this->assertTrue(Hash::check('Password123!', $created->password));
    }

    public function test_create_rejects_duplicate_email(): void
    {
        $owner = $this->makeUser('owner');
        $this->makeUser('user', ['email' => 'taken@example.com']);

        $response = $this->actingAs($owner)->from(route('owner.users.create'))
            ->post(route('owner.users.store'), [
                'name' => 'Dup',
                'email' => 'taken@example.com',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
            ]);

        $response->assertSessionHasErrors('email');
        $this->assertSame(1, User::where('email', 'taken@example.com')->count());
    }

    public function test_create_rejects_invalid_data(): void
    {
        $owner = $this->makeUser('owner');

        $response = $this->actingAs($owner)->from(route('owner.users.create'))
            ->post(route('owner.users.store'), [
                'name' => '',
                'email' => 'not-an-email',
                'password' => 'short',
                'password_confirmation' => 'different',
            ]);

        $response->assertSessionHasErrors(['name', 'email', 'password']);
        $this->assertDatabaseMissing('users', ['email' => 'not-an-email']);
    }

    public function test_create_ignores_injected_role_and_permission_fields(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)->post(route('owner.users.store'), [
            'name' => 'Sneaky',
            'email' => 'sneaky@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'owner',
            'roles' => ['owner'],
            'permission' => 'manage-users',
            'is_active' => false,
        ]);

        $created = User::where('email', 'sneaky@example.com')->first();
        $this->assertNotNull($created);
        $this->assertTrue($created->hasRole('user'));
        $this->assertFalse($created->hasRole('owner'));
        // is_active must NOT be settable from the request — stays active.
        $this->assertTrue($created->is_active);
    }

    public function test_regular_user_and_guest_cannot_access_create(): void
    {
        $user = $this->makeUser('user');

        $this->actingAs($user)->get(route('owner.users.create'))->assertForbidden();
        $this->actingAs($user)->post(route('owner.users.store'), [])->assertForbidden();
    }

    public function test_guest_cannot_access_create(): void
    {
        // A fresh guest (no prior authentication) is redirected to login.
        $this->get(route('owner.users.create'))->assertRedirect(route('login'));
        $this->post(route('owner.users.store'), [])->assertRedirect(route('login'));
    }

    // ── Edit ────────────────────────────────────────────────────────────

    public function test_owner_can_open_edit_form_for_normal_user(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['name' => 'Editable Person']);

        $this->actingAs($owner)
            ->get(route('owner.users.edit', $target))
            ->assertOk()
            ->assertSee('Edit User')
            ->assertSee('Editable Person');
    }

    public function test_owner_can_update_name_and_email(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['name' => 'Old Name', 'email' => 'old@example.com']);
        $originalHash = $target->password;

        $response = $this->actingAs($owner)->put(route('owner.users.update', $target), [
            'name' => 'New Name',
            'email' => 'new@example.com',
            'password' => '',
            'password_confirmation' => '',
        ]);

        $response->assertRedirect(route('owner.users.index'));
        $response->assertSessionHas('success');

        $target->refresh();
        $this->assertSame('New Name', $target->name);
        $this->assertSame('new@example.com', $target->email);
        // Blank password fields preserve the existing password.
        $this->assertSame($originalHash, $target->password);
    }

    public function test_update_accepts_unchanged_email(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['name' => 'Same Email', 'email' => 'same@example.com']);

        $response = $this->actingAs($owner)->put(route('owner.users.update', $target), [
            'name' => 'Same Email Updated',
            'email' => 'same@example.com', // unchanged — must be allowed
        ]);

        $response->assertRedirect(route('owner.users.index'));
        $response->assertSessionHasNoErrors();
        $this->assertSame('Same Email Updated', $target->fresh()->name);
    }

    public function test_update_rejects_email_conflict_with_another_account(): void
    {
        $owner = $this->makeUser('owner');
        $this->makeUser('user', ['email' => 'other@example.com']);
        $target = $this->makeUser('user', ['email' => 'target@example.com']);

        $response = $this->actingAs($owner)->from(route('owner.users.edit', $target))
            ->put(route('owner.users.update', $target), [
                'name' => 'Target',
                'email' => 'other@example.com', // belongs to someone else
            ]);

        $response->assertSessionHasErrors('email');
        $this->assertSame('target@example.com', $target->fresh()->email);
    }

    public function test_update_with_new_password_hashes_and_changes_it(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['email' => 'pw@example.com']);
        $originalHash = $target->password;

        $response = $this->actingAs($owner)->put(route('owner.users.update', $target), [
            'name' => $target->name,
            'email' => $target->email,
            'password' => 'BrandNewPass456!',
            'password_confirmation' => 'BrandNewPass456!',
        ]);

        $response->assertRedirect(route('owner.users.index'));
        $target->refresh();
        $this->assertNotSame($originalHash, $target->password);
        $this->assertTrue(Hash::check('BrandNewPass456!', $target->password));
    }

    public function test_update_rejects_mismatched_password_confirmation(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user');

        $response = $this->actingAs($owner)->from(route('owner.users.edit', $target))
            ->put(route('owner.users.update', $target), [
                'name' => $target->name,
                'email' => $target->email,
                'password' => 'BrandNewPass456!',
                'password_confirmation' => 'DifferentPass!',
            ]);

        $response->assertSessionHasErrors('password');
    }

    public function test_edit_cannot_target_an_owner_account(): void
    {
        $actor = $this->makeUser('owner');
        $otherOwner = $this->makeUser('owner', ['name' => 'Other Owner']);

        // Edit form is blocked for owner targets.
        $this->actingAs($actor)->get(route('owner.users.edit', $otherOwner))
            ->assertRedirect(route('owner.users.index'))
            ->assertSessionHas('error');

        // Update is blocked too, and no change is persisted.
        $this->actingAs($actor)->put(route('owner.users.update', $otherOwner), [
            'name' => 'Hijacked',
            'email' => 'hijack@example.com',
        ])->assertSessionHas('error');

        $this->assertSame('Other Owner', $otherOwner->fresh()->name);
    }

    public function test_owner_cannot_edit_own_account_here(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)->get(route('owner.users.edit', $owner))
            ->assertRedirect(route('owner.users.index'))
            ->assertSessionHas('error');
    }

    public function test_update_does_not_change_role_via_injected_fields(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['email' => 'keeprole@example.com']);

        $this->actingAs($owner)->put(route('owner.users.update', $target), [
            'name' => $target->name,
            'email' => $target->email,
            'role' => 'owner',
            'roles' => ['owner'],
            'is_active' => false,
        ]);

        $target->refresh();
        $this->assertTrue($target->hasRole('user'));
        $this->assertFalse($target->hasRole('owner'));
        // Status is not editable from this form.
        $this->assertTrue($target->is_active);
    }

    public function test_regular_user_and_guest_cannot_access_edit(): void
    {
        $user = $this->makeUser('user');
        $target = $this->makeUser('user');

        $this->actingAs($user)->get(route('owner.users.edit', $target))->assertForbidden();
        $this->actingAs($user)->put(route('owner.users.update', $target), [])->assertForbidden();
    }

    public function test_guest_cannot_access_edit(): void
    {
        $target = $this->makeUser('user');

        $this->get(route('owner.users.edit', $target))->assertRedirect(route('login'));
        $this->put(route('owner.users.update', $target), [])->assertRedirect(route('login'));
    }
}
