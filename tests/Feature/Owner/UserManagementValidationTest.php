<?php

namespace Tests\Feature\Owner;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserManagementValidationTest extends TestCase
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

    private function payload(array $o = []): array
    {
        return array_merge([
            'name' => 'New Person',
            'email' => 'new.person@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ], $o);
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    // ── Password confirmation ─────────────────────────────────────────────

    public function test_matching_password_is_accepted_hashed_once_and_can_log_in(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)->post(route('owner.users.store'), $this->payload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('owner.users.index'));

        $created = User::where('email', 'new.person@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('Password123!', $created->password));
        $this->assertStringStartsWith('$2y$', $created->password); // single bcrypt hash

        Auth::logout();
        $this->post('/login', ['email' => 'new.person@example.com', 'password' => 'Password123!']);
        $this->assertAuthenticatedAs($created);
    }

    public function test_mismatched_confirmation_is_rejected(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)->from(route('owner.users.create'))
            ->post(route('owner.users.store'), $this->payload(['password_confirmation' => 'Other123!x']))
            ->assertSessionHasErrors('password');

        $this->assertDatabaseMissing('users', ['email' => 'new.person@example.com']);
    }

    public function test_missing_password_is_required(): void
    {
        $owner = $this->makeUser('owner');
        $data = $this->payload();
        unset($data['password'], $data['password_confirmation']);

        $this->actingAs($owner)->post(route('owner.users.store'), $data)
            ->assertSessionHasErrors(['password', 'password_confirmation']);
    }

    public function test_missing_confirmation_has_its_own_required_error(): void
    {
        $owner = $this->makeUser('owner');
        $data = $this->payload();
        unset($data['password_confirmation']);

        $this->actingAs($owner)->post(route('owner.users.store'), $data)
            ->assertSessionHasErrors(['password_confirmation' => 'Please confirm the password.']);
        $this->assertDatabaseMissing('users', ['email' => 'new.person@example.com']);
    }

    // ── All errors together ───────────────────────────────────────────────

    public function test_empty_create_post_returns_all_mandatory_errors_together(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)->post(route('owner.users.store'), [])
            ->assertSessionHasErrors(['name', 'email', 'password', 'password_confirmation']);
    }

    public function test_multiple_invalid_fields_report_together(): void
    {
        $owner = $this->makeUser('owner');

        $response = $this->actingAs($owner)->post(route('owner.users.store'), [
            'name' => '',
            'email' => 'bad-email',
            'password' => 'short',
            'password_confirmation' => 'different',
        ]);

        $response->assertSessionHasErrors(['name', 'email', 'password']);
        $this->assertGreaterThanOrEqual(3, count(session('errors')->getBags()['default']->keys()));
    }

    public function test_rendered_create_form_structure_and_error_placement(): void
    {
        $owner = $this->makeUser('owner');

        $html = $this->actingAs($owner)->get(route('owner.users.create'))->assertOk()->getContent();
        $x = $this->xpath($html);

        $form = $x->query('//form[@action="' . route('owner.users.store') . '"]');
        $this->assertSame(1, $form->length);
        foreach (['name', 'email', 'password', 'password_confirmation'] as $n) {
            $this->assertSame(1, $x->query('//form[@action="' . route('owner.users.store') . '"]//input[@name="' . $n . '"]')->length, $n);
            $this->assertSame(1, $x->query('//*[@id="' . $n . '"]')->length, "unique id {$n}");
        }
        $this->assertSame(0, $x->query('//input[@form]')->length);
        $this->assertSame(0, $x->query('//form//form')->length);
        foreach (['password', 'password_confirmation'] as $n) {
            $this->assertSame(1, $x->query('//button[@aria-controls="' . $n . '"]')->length);
            $this->assertSame(1, $x->query('//input[@id="' . $n . '"]/following-sibling::button[@aria-controls="' . $n . '"]')->length);
        }

        // Failed submit (empty): each error appears inside its own .dash-field.
        $page = $this->actingAs($owner)->followingRedirects()
            ->from(route('owner.users.create'))
            ->post(route('owner.users.store'), [])->getContent();
        $x = $this->xpath($page);
        foreach (['name', 'email', 'password', 'password_confirmation'] as $n) {
            $this->assertSame(
                1,
                $x->query('//div[contains(@class,"dash-field")][.//input[@id="' . $n . '"]]/span[contains(@class,"dash-field-error")]')->length,
                "error under {$n}"
            );
            $this->assertSame(1, $x->query('//input[@id="' . $n . '" and contains(@class,"is-invalid")]')->length, "invalid style {$n}");
        }
    }

    public function test_client_validation_script_is_present_and_has_no_lowercase_rule(): void
    {
        $owner = $this->makeUser('owner');

        foreach ([route('owner.users.create'), route('owner.users.edit', $this->makeUser('user'))] as $url) {
            $this->actingAs($owner)->get($url)->assertOk()
                ->assertSee('jquery.validate.min.js', false)
                ->assertSee('focusInvalid: false', false)
                ->assertSee("equalTo: '#password'", false)
                ->assertDontSee('lowercase');
        }
    }

    // ── Email ─────────────────────────────────────────────────────────────

    public static function emailProvider(): array
    {
        return [
            'mixed' => ['CherubSharma@gmail.com'],
            'upper' => ['CHERUBSHARMA@GMAIL.COM'],
            'lower' => ['cherubsharma@gmail.com'],
            'dotted mixed' => ['Cherub.Sharma@Gmail.com'],
            'padded' => ['  Padded.User@Example.com  '],
        ];
    }

    /** @dataProvider emailProvider */
    public function test_any_case_email_is_accepted_and_stored_canonical(string $email): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)->post(route('owner.users.store'), $this->payload(['email' => $email]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', ['email' => mb_strtolower(trim($email))]);
    }

    public function test_invalid_email_formats_are_rejected(): void
    {
        $owner = $this->makeUser('owner');

        foreach (['plain', 'a@', '@b.com', 'a b@c.com'] as $bad) {
            $this->actingAs($owner)->post(route('owner.users.store'), $this->payload(['email' => $bad]))
                ->assertSessionHasErrors('email');
        }
    }

    public function test_case_variant_duplicate_is_rejected_without_second_row(): void
    {
        $owner = $this->makeUser('owner');
        $this->makeUser('user', ['email' => 'dup@example.com']);

        $this->actingAs($owner)->post(route('owner.users.store'), $this->payload(['email' => 'DUP@Example.com']))
            ->assertSessionHasErrors('email');

        $this->assertSame(1, User::whereRaw('lower(email) = ?', ['dup@example.com'])->count());
    }

    public function test_edit_accepts_own_email_in_other_case_and_rejects_others_email(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['email' => 'mine@example.com']);
        $this->makeUser('user', ['email' => 'other@example.com']);

        $this->actingAs($owner)->put(route('owner.users.update', $target), [
            'name' => 'T', 'email' => 'MINE@Example.com',
        ])->assertSessionHasNoErrors();

        $this->actingAs($owner)->put(route('owner.users.update', $target), [
            'name' => 'T', 'email' => 'OTHER@example.com',
        ])->assertSessionHasErrors('email');
    }

    // ── Edit passwords ────────────────────────────────────────────────────

    public function test_edit_blank_password_keeps_hash(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user');
        $hash = $target->password;

        $this->actingAs($owner)->put(route('owner.users.update', $target), [
            'name' => 'X', 'email' => $target->email, 'password' => '', 'password_confirmation' => '',
        ])->assertSessionHasNoErrors();

        $this->assertSame($hash, $target->fresh()->password);
    }

    public function test_edit_password_without_confirmation_errors(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user');

        $this->actingAs($owner)->put(route('owner.users.update', $target), [
            'name' => 'X', 'email' => $target->email, 'password' => 'BrandNewPass456!',
        ])->assertSessionHasErrors('password_confirmation');
    }

    public function test_edit_password_mismatch_errors(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user');

        $this->actingAs($owner)->put(route('owner.users.update', $target), [
            'name' => 'X', 'email' => $target->email,
            'password' => 'BrandNewPass456!', 'password_confirmation' => 'Nope12345!x',
        ])->assertSessionHasErrors('password');
    }

    // ── Activate / deactivate UI ──────────────────────────────────────────

    public function test_index_shows_activate_and_deactivate_never_reactivate(): void
    {
        $owner = $this->makeUser('owner');
        $this->makeUser('user', ['name' => 'Active One']);
        $this->makeUser('user', ['name' => 'Inactive One', 'is_active' => false]);

        $response = $this->actingAs($owner)->get(route('owner.users.index'))->assertOk();
        $response->assertSee('Deactivate');
        $response->assertSee('Activate');
        $response->assertSee('data-status-action="activate"', false);
        $response->assertSee('data-status-action="deactivate"', false);
        $response->assertDontSee('Reactivate');
        $response->assertDontSee('reactivate');
    }

    public function test_status_flash_messages_use_activate_wording(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['name' => 'Flashy']);

        $this->actingAs($owner)->patch(route('owner.users.status', $target))
            ->assertSessionHas('success', "Flashy's account has been deactivated.");
        $this->assertFalse($target->fresh()->is_active);

        $this->actingAs($owner)->patch(route('owner.users.status', $target))
            ->assertSessionHas('success', "Flashy's account has been activated.");
        $this->assertTrue($target->fresh()->is_active);
    }

    // ── Security ──────────────────────────────────────────────────────────

    public function test_normal_user_and_guest_blocked_from_all_management_routes(): void
    {
        $user = $this->makeUser('user');
        $target = $this->makeUser('user');

        $this->actingAs($user)->post(route('owner.users.store'), $this->payload())->assertForbidden();
        $this->actingAs($user)->put(route('owner.users.update', $target), $this->payload())->assertForbidden();
        $this->actingAs($user)->patch(route('owner.users.status', $target))->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'new.person@example.com']);

        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->post(route('owner.users.store'), $this->payload())->assertRedirect(route('login'));
        $this->patch(route('owner.users.status', $target))->assertRedirect(route('login'));
    }

    public function test_public_registration_assigns_only_user_role(): void
    {
        $this->post('/register', [
            'name' => 'Pub', 'email' => 'pub@example.com',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!',
            'role' => 'owner',
        ]);

        $u = User::where('email', 'pub@example.com')->firstOrFail();
        $this->assertSame(['user'], $u->getRoleNames()->all());
    }

    public function test_exactly_one_owner_after_creating_users(): void
    {
        $owner = $this->makeUser('owner');
        $this->actingAs($owner)->post(route('owner.users.store'), $this->payload(['role' => 'owner']));

        $this->assertSame(1, User::role('owner')->count());
    }
}
