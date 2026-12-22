<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Email trim + mb_strtolower normalisation in Owner Create/Edit User and both
 * My Profile forms.
 */
class EmailNormalizationTest extends TestCase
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

    private function createPayload(string $email): array
    {
        return [
            'name' => 'New Person',
            'email' => $email,
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ];
    }

    // ── Owner Create User ───────────────────────────────────────────────

    public function test_create_stores_uppercase_email_lowercased(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)
            ->post(route('owner.users.store'), $this->createPayload('CherubSharma@Gmail.com'))
            ->assertRedirect(route('owner.users.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', ['email' => 'cherubsharma@gmail.com']);
        $this->assertTrue(User::where('email', 'cherubsharma@gmail.com')->first()->hasRole('user'));
    }

    public function test_create_trims_whitespace_tabs_and_newlines(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)
            ->post(route('owner.users.store'), $this->createPayload("  \t Padded@Example.com \n "))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', ['email' => 'padded@example.com']);
    }

    public function test_create_rejects_differently_cased_duplicate(): void
    {
        $owner = $this->makeUser('owner');
        $this->makeUser('user', ['email' => 'existing@example.com']);
        $before = User::count();

        $this->actingAs($owner)
            ->post(route('owner.users.store'), $this->createPayload('EXISTING@Example.com'))
            ->assertSessionHasErrors('email');

        $this->assertSame($before, User::count());
    }

    public function test_create_rejects_blank_and_invalid_email(): void
    {
        $owner = $this->makeUser('owner');
        $before = User::count();

        $this->actingAs($owner)
            ->post(route('owner.users.store'), $this->createPayload('   '))
            ->assertSessionHasErrors('email');
        $this->actingAs($owner)
            ->post(route('owner.users.store'), $this->createPayload('Not An Email'))
            ->assertSessionHasErrors('email');

        $this->assertSame($before, User::count());
    }

    public function test_create_authorization_is_enforced(): void
    {
        $user = $this->makeUser('user');

        $this->actingAs($user)->get(route('owner.users.create'))->assertForbidden();
        $this->actingAs($user)
            ->post(route('owner.users.store'), $this->createPayload('x@example.com'))
            ->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'x@example.com']);

        auth()->logout();
        $this->post(route('owner.users.store'), $this->createPayload('x@example.com'))
            ->assertRedirect(route('login'));
    }

    public function test_create_still_ignores_injected_role(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)
            ->post(route('owner.users.store'), $this->createPayload('Inject@Example.com') + [
                'role' => 'owner',
                'roles' => ['owner'],
                'permissions' => ['manage users'],
            ]);

        $created = User::where('email', 'inject@example.com')->firstOrFail();
        $this->assertTrue($created->hasRole('user'));
        $this->assertFalse($created->hasRole('owner'));
        $this->assertSame(1, User::role('owner')->count());
    }

    // ── Owner Edit User ─────────────────────────────────────────────────

    public function test_update_normalises_uppercase_email(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['email' => 'old@example.com']);

        $this->actingAs($owner)
            ->put(route('owner.users.update', $target), ['name' => 'Renamed', 'email' => '  New.Mail@EXAMPLE.com '])
            ->assertRedirect(route('owner.users.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame('new.mail@example.com', $target->fresh()->email);
    }

    public function test_update_accepts_same_email_in_other_case_or_padding(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['email' => 'same@example.com']);

        $this->actingAs($owner)
            ->put(route('owner.users.update', $target), ['name' => 'Same', 'email' => ' SAME@Example.com '])
            ->assertSessionHasNoErrors();

        $this->assertSame('same@example.com', $target->fresh()->email);
        $this->assertSame('Same', $target->fresh()->name);
    }

    public function test_update_rejects_another_users_email_in_any_case(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['email' => 'target@example.com']);
        $this->makeUser('user', ['email' => 'taken@example.com']);

        $this->actingAs($owner)
            ->put(route('owner.users.update', $target), ['name' => 'T', 'email' => 'TAKEN@example.com'])
            ->assertSessionHasErrors('email');

        $this->assertSame('target@example.com', $target->fresh()->email);
    }

    public function test_update_rejects_blank_email(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['email' => 'target@example.com']);

        $this->actingAs($owner)
            ->put(route('owner.users.update', $target), ['name' => 'T', 'email' => '  '])
            ->assertSessionHasErrors('email');

        $this->assertSame('target@example.com', $target->fresh()->email);
    }

    public function test_update_still_blocks_owner_accounts_and_non_owners(): void
    {
        $owner = $this->makeUser('owner');
        $otherOwner = $this->makeUser('owner', ['email' => 'other.owner@example.com']);
        $target = $this->makeUser('user', ['email' => 'target@example.com']);

        $this->actingAs($owner)
            ->put(route('owner.users.update', $otherOwner), ['name' => 'X', 'email' => 'CHANGED@example.com'])
            ->assertRedirect(route('owner.users.index'))
            ->assertSessionHas('error');
        $this->assertSame('other.owner@example.com', $otherOwner->fresh()->email);

        $this->actingAs($this->makeUser('user'))
            ->put(route('owner.users.update', $target), ['name' => 'X', 'email' => 'changed@example.com'])
            ->assertForbidden();
        $this->assertSame('target@example.com', $target->fresh()->email);
    }

    // ── My Profile (owner + regular user) ───────────────────────────────

    public static function profileRoutes(): array
    {
        return [
            'owner profile' => ['owner', 'owner.profile.update'],
            'user profile' => ['user', 'user.profile.update'],
        ];
    }

    #[DataProvider('profileRoutes')]
    public function test_profile_normalises_email(string $role, string $route): void
    {
        $me = $this->makeUser($role, ['email' => 'me@example.com']);

        $this->actingAs($me)
            ->patch(route($route), ['name' => 'Me', 'email' => "  Me.New@Example.COM\t"])
            ->assertSessionHasNoErrors();

        $this->assertSame('me.new@example.com', $me->fresh()->email);
    }

    #[DataProvider('profileRoutes')]
    public function test_profile_keeps_current_email_in_any_case(string $role, string $route): void
    {
        $me = $this->makeUser($role, ['email' => 'me@example.com']);

        $this->actingAs($me)
            ->patch(route($route), ['name' => 'Renamed', 'email' => ' ME@example.com '])
            ->assertSessionHasNoErrors();

        $this->assertSame('me@example.com', $me->fresh()->email);
        $this->assertSame('Renamed', $me->fresh()->name);
    }

    #[DataProvider('profileRoutes')]
    public function test_profile_rejects_another_users_email_in_any_case(string $role, string $route): void
    {
        $me = $this->makeUser($role, ['email' => 'me@example.com']);
        $this->makeUser('user', ['email' => 'taken@example.com']);

        $this->actingAs($me)
            ->patch(route($route), ['name' => 'Me', 'email' => 'TAKEN@Example.com'])
            ->assertSessionHasErrors('email');

        $this->assertSame('me@example.com', $me->fresh()->email);
    }

    #[DataProvider('profileRoutes')]
    public function test_profile_rejects_blank_email(string $role, string $route): void
    {
        $me = $this->makeUser($role, ['email' => 'me@example.com']);

        $this->actingAs($me)
            ->patch(route($route), ['name' => 'Me', 'email' => '   '])
            ->assertSessionHasErrors('email');
    }

    #[DataProvider('profileRoutes')]
    public function test_profile_ignores_role_permission_and_status_injection(string $role, string $route): void
    {
        $me = $this->makeUser($role, ['email' => 'me@example.com']);
        if ($role === 'user') {
            $this->makeUser('owner', ['email' => 'the.owner@example.com']);
        }

        $this->actingAs($me)
            ->patch(route($route), [
                'name' => 'Me',
                'email' => 'ME@example.com',
                'role' => 'owner',
                'roles' => ['owner'],
                'permissions' => ['manage users'],
                'is_active' => 0,
                'id' => 999,
            ])
            ->assertSessionHasNoErrors();

        $fresh = $me->fresh();
        $this->assertTrue($fresh->hasRole($role));
        $this->assertSame(1, $fresh->roles()->count());
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertSame($me->id, $fresh->id);
        $this->assertSame(1, User::role('owner')->count());
    }

    public function test_password_change_flows_still_work(): void
    {
        $owner = $this->makeUser('owner');
        $user = $this->makeUser('user');
        $payload = [
            'current_password' => 'Password123!',
            'password' => 'NewPassword456!',
            'password_confirmation' => 'NewPassword456!',
        ];

        $this->actingAs($owner)->put(route('owner.profile.password'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('NewPassword456!', $owner->fresh()->password));

        $this->actingAs($user)->put(route('user.profile.password'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('NewPassword456!', $user->fresh()->password));
    }
}
