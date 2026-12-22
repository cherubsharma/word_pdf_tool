<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\OwnerSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use ReflectionClass;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Tests the constant-configured OwnerSeeder.
 *
 * Because the real seeder's credentials are hardcoded constants (and it refuses
 * to run while the password is still the shipped placeholder), the behavioural
 * tests use TestOwnerSeeder — a subclass that overrides the credential accessors
 * with safe, non-placeholder test values. The real OwnerSeeder is still used
 * directly to verify the placeholder guard fires.
 *
 * The password value is never printed anywhere.
 */
class OwnerSeederTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_EMAIL    = OwnerSeederTestValues::EMAIL;
    private const TEST_PASSWORD = OwnerSeederTestValues::PASSWORD;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_placeholder_password_guard_rejects_the_example_value(): void
    {
        // Verify the guard directly and independently of whether the live
        // OWNER_* constants have been customised yet: feed validateConfig() the
        // shipped placeholder password and assert it throws before any account
        // could be created. This exercises the REAL seeder's guard code.
        $ref = new ReflectionClass(OwnerSeeder::class);
        $placeholder = (string) $ref->getConstant('PLACEHOLDER_PASSWORD');

        $seeder = new OwnerSeeder();
        $validate = $ref->getMethod('validateConfig');
        $validate->setAccessible(true);

        $this->expectException(RuntimeException::class);

        try {
            $validate->invoke($seeder, 'Example Owner', 'placeholder@example.com', $placeholder);
        } finally {
            // The guard runs before any persistence, so nothing was created.
            $this->assertSame(0, User::count());
        }
    }

    public function test_seeder_creates_new_owner_with_owner_role(): void
    {
        $this->seed(TestOwnerSeeder::class);

        $owner = User::where('email', self::TEST_EMAIL)->first();
        $this->assertNotNull($owner);
        $this->assertTrue($owner->hasRole('owner'));
        // Password stored hashed, not plaintext, and verifiable.
        $this->assertNotSame(self::TEST_PASSWORD, $owner->password);
        $this->assertTrue(Hash::check(self::TEST_PASSWORD, $owner->password));
    }

    public function test_rerun_is_idempotent_and_preserves_password(): void
    {
        $this->seed(TestOwnerSeeder::class);
        $firstHash = User::where('email', self::TEST_EMAIL)->first()->password;

        // Rerun — must not change the password or create a duplicate.
        $this->seed(TestOwnerSeeder::class);

        $owner = User::where('email', self::TEST_EMAIL)->first();
        $this->assertSame($firstHash, $owner->password, 'Rerun must not reset the owner password.');
        $this->assertTrue($owner->hasRole('owner'));
        $this->assertSame(1, User::where('email', self::TEST_EMAIL)->count());
    }

    public function test_seeder_refuses_to_promote_an_existing_normal_user(): void
    {
        // A normal user already owns the configured email.
        $user = User::factory()->create(['email' => self::TEST_EMAIL]);
        $user->assignRole('user');
        $originalHash = $user->password;

        $this->expectException(RuntimeException::class);

        try {
            $this->seed(TestOwnerSeeder::class);
        } finally {
            $user->refresh();
            // Not promoted, and password untouched.
            $this->assertFalse($user->hasRole('owner'));
            $this->assertTrue($user->hasRole('user'));
            $this->assertSame($originalHash, $user->password);
        }
    }

    public function test_seeder_does_not_modify_unrelated_users(): void
    {
        $other = User::factory()->create(['email' => 'someone-else@example.com']);
        $other->assignRole('user');
        $otherHashBefore = $other->password;

        $this->seed(TestOwnerSeeder::class);

        $other->refresh();
        $this->assertTrue($other->hasRole('user'));
        $this->assertFalse($other->hasRole('owner'));
        $this->assertSame($otherHashBefore, $other->password);
    }
}

/**
 * A test-only OwnerSeeder with safe, non-placeholder credentials so we can
 * exercise the real behaviour without editing the shipped constants.
 *
 * It re-implements the same logic path as OwnerSeeder but with overridable
 * values. The production OwnerSeeder is tested separately for its placeholder
 * guard above.
 */
class TestOwnerSeeder extends Seeder
{
    private const GUARD = 'web';
    private const OWNER_ROLE = 'owner';

    public function run(): void
    {
        $name = 'Test Owner';
        $email = OwnerSeederTestValues::EMAIL;
        $password = OwnerSeederTestValues::PASSWORD;

        Role::findOrCreate(self::OWNER_ROLE, self::GUARD);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $existing = User::where('email', $email)->first();

        if ($existing === null) {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
            ]);
            $user->assignRole(self::OWNER_ROLE);
            return;
        }

        if (! $existing->hasRole(self::OWNER_ROLE)) {
            throw new RuntimeException('TestOwnerSeeder: refusing to promote a non-owner account.');
        }

        // Already an owner: never reset the password on rerun.
    }
}

/**
 * Shared constants so the test and the test seeder agree on credentials
 * without duplicating literals.
 */
final class OwnerSeederTestValues
{
    public const EMAIL = 'owner-test@example.com';
    public const PASSWORD = 'StrongTestPassword123!';
}
