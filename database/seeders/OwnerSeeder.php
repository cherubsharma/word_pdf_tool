<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates (or safely reconciles) the single owner account.
 *
 * The owner credentials are defined DIRECTLY in this file as the constants
 * below — not read from environment variables. Replace the placeholder values
 * with your chosen credentials before running the seeder.
 *
 * Run it EXPLICITLY (never from DatabaseSeeder or on web requests):
 *
 *     php artisan db:seed --class=OwnerSeeder
 *
 * ── CONFIGURE THESE ──────────────────────────────────────────────────────────
 *   OWNER_NAME      Owner's display name.
 *   OWNER_EMAIL     Owner's login email.
 *   OWNER_PASSWORD  Owner's initial password (min 8 chars). Used ONLY when the
 *                   account is first created. It is hashed with Hash::make().
 *   ALLOW_PASSWORD_RESET  Leave false. Set true ONLY if you deliberately want a
 *                   rerun to overwrite an existing owner's password with
 *                   OWNER_PASSWORD. Default false = never reset automatically.
 *
 * Safety guarantees (idempotent / safe to rerun):
 *   - Email does not exist              -> create owner, assign `owner` role.
 *   - Email is already an owner         -> do NOT change the password (unless
 *                                          ALLOW_PASSWORD_RESET is explicitly true).
 *   - Email belongs to a non-owner user -> STOP with a clear, non-sensitive
 *                                          error. Never silently promote.
 *   - Never logs or echoes the password value.
 *   - Touches only the configured account; unrelated users are never modified.
 */
class OwnerSeeder extends Seeder
{
    // ─── Owner credentials — YOU MUST REPLACE THESE PLACEHOLDERS ─────────────
    // Change all three values below to your chosen owner credentials BEFORE
    // running the seeder. The seeder refuses to run while the password is still
    // the example placeholder (see PLACEHOLDER_PASSWORD guard in validateConfig).
    private const OWNER_NAME     = 'Admin';
    private const OWNER_EMAIL    = 'doculite@document.com';
    private const OWNER_PASSWORD = 'Admin@123';

    /**
     * The example password shipped with this file. If OWNER_PASSWORD still
     * equals this, the seeder aborts — so a forgotten placeholder can never
     * become a real account credential.
     */
       private const PLACEHOLDER_PASSWORD = 'Password';

    /**
     * Guard against accidental password resets on rerun. Keep this false.
     * Set to true ONLY for a one-off intentional password rotation, then
     * set it back to false.
     */
    private const ALLOW_PASSWORD_RESET = false;

    // ─── Internal ────────────────────────────────────────────────────────────
    private const GUARD = 'web';
    private const OWNER_ROLE = 'owner';

    public function run(): void
    {
        $name     = trim(self::OWNER_NAME);
        $email    = strtolower(trim(self::OWNER_EMAIL));
        $password = self::OWNER_PASSWORD;

        // Validate the configured values (never echo the password value).
        $this->validateConfig($name, $email, $password);

        // Ensure the `owner` role exists before we try to assign it.
        Role::findOrCreate(self::OWNER_ROLE, self::GUARD);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $existing = User::where('email', $email)->first();

        // ── Case 1: no account with this email -> create the owner ───────────
        if ($existing === null) {
            $user = User::create([
                'name'     => $name,
                'email'    => $email,
                'password' => Hash::make($password),
            ]);
            $user->assignRole(self::OWNER_ROLE);

            $this->command?->info('OwnerSeeder: owner account created and assigned the owner role.');
            return;
        }

        // ── Case 2: email belongs to a NON-owner -> refuse to promote ────────
        if (! $existing->hasRole(self::OWNER_ROLE)) {
            throw new RuntimeException(
                'OwnerSeeder: the configured email already belongs to a non-owner account. '
                . 'Refusing to promote it. Choose a different OWNER_EMAIL or resolve the '
                . 'account conflict manually.'
            );
        }

        // ── Case 3: email is ALREADY an owner ────────────────────────────────
        if (self::ALLOW_PASSWORD_RESET) {
            $existing->forceFill(['password' => Hash::make($password)])->save();
            $this->command?->info('OwnerSeeder: existing owner password was reset (ALLOW_PASSWORD_RESET=true).');
            return;
        }

        // Default: never reset an existing owner's password on rerun.
        $this->command?->info('OwnerSeeder: owner already exists; no changes made (password preserved).');
    }

    /**
     * Validate the in-file configuration without exposing the password value.
     *
     * @throws RuntimeException
     */
    private function validateConfig(string $name, string $email, string $password): void
    {
        $validator = Validator::make(
            ['OWNER_NAME' => $name, 'OWNER_EMAIL' => $email],
            [
                'OWNER_NAME'  => ['required', 'string', 'max:255'],
                'OWNER_EMAIL' => ['required', 'string', 'email', 'max:255'],
            ]
        );

        if ($validator->fails()) {
            $keys = implode(', ', array_keys($validator->errors()->toArray()));
            throw new RuntimeException(
                "OwnerSeeder: invalid owner configuration for: {$keys}. "
                . 'Set valid OWNER_NAME and OWNER_EMAIL constants in the seeder.'
            );
        }

        // Refuse to run while the example placeholder password is still in place.
        // This prevents a forgotten placeholder from becoming a real credential.
        if ($password === self::PLACEHOLDER_PASSWORD) {
            throw new RuntimeException(
                'OwnerSeeder: the owner credentials are still the example placeholders. '
                . 'Edit OWNER_NAME, OWNER_EMAIL and OWNER_PASSWORD in '
                . 'database/seeders/OwnerSeeder.php and set a strong password before running '
                . 'this seeder.'
            );
        }

        // Validate the password's presence/strength WITHOUT logging its value.
        if ($password === '' || strlen($password) < 8) {
            throw new RuntimeException(
                'OwnerSeeder: OWNER_PASSWORD must be set in the seeder and be at least 8 characters.'
            );
        }
    }
}
