<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RegistrationValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ], $overrides);
    }

    private function submit(array $data)
    {
        return $this->from('/register')->post('/register', $data);
    }

    // 1 ─ empty submission: every field reported together
    public function test_empty_submission_reports_all_required_fields_together(): void
    {
        $response = $this->submit([]);

        $response->assertRedirect('/register');
        $response->assertSessionHasErrors(['name', 'email', 'password', 'password_confirmation']);

        $page = $this->followingRedirects()->from('/register')->post('/register', []);
        $page->assertSee('Please enter your full name.');
        $page->assertSee('Please enter your email address.');
        $page->assertSee('Please choose a password.');
        $page->assertSee('Please confirm your password.');

        // Each message sits directly under its own field (inside the same .auth-field).
        $xp = $this->xpath($page->getContent());
        foreach (['name', 'email', 'password', 'password_confirmation'] as $field) {
            $this->assertSame(
                1,
                $xp->query("//div[contains(@class,'auth-field')][.//input[@name='$field']]/span[@data-server-error]")->length,
                "Error for $field must be rendered below the field"
            );
            $this->assertStringContainsString(
                'input-error',
                $xp->query("//input[@name='$field']")->item(0)->getAttribute('class')
            );
        }
        $this->assertGuest();
    }

    // 2 ─ upper-case / padded email is normalised, not rejected
    public function test_uppercase_padded_email_is_normalised_and_stored_lowercase(): void
    {
        $response = $this->submit($this->payload(['email' => '  CherubSharma@Gmail.com ']));

        $response->assertSessionHasNoErrors();
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['email' => 'cherubsharma@gmail.com']);
        $this->assertSame(1, User::count());
    }

    // 3 ─ invalid email only errors on email
    public function test_invalid_email_errors_only_on_email(): void
    {
        $response = $this->submit($this->payload(['email' => 'not-an-email']));

        $response->assertSessionHasErrors(['email']);
        $this->assertSame(['email'], array_keys(session('errors')->getBag('default')->toArray()));
        $this->assertGuest();
    }

    // 4 ─ duplicate incl. different case
    public function test_duplicate_email_is_rejected_case_insensitively(): void
    {
        User::factory()->create(['email' => 'existing@example.com']);

        $response = $this->submit($this->payload(['email' => 'EXISTING@Example.com']));

        $response->assertRedirect('/register');
        $response->assertSessionHasErrors(['email']);
        $this->assertSame(1, User::count());
        $this->assertGuest();
    }

    // 5 ─ matching passwords succeed
    public function test_matching_passwords_register_successfully(): void
    {
        $response = $this->submit($this->payload());

        $response->assertRedirect(route('user.dashboard'));
        $this->assertAuthenticated();
        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('Password123!', $user->password));
    }

    // 5b ─ passwords with surrounding spaces / unicode still match (both sides identical)
    public function test_identical_unusual_passwords_are_accepted_as_matching(): void
    {
        foreach (['Pässwörd 123! ', "  Pa55word!!  ", 'P@ss"w\'ord<>&1'] as $i => $pw) {
            $this->post('/logout');
            $this->post('/register', $this->payload([
                'email' => "u$i@example.com",
                'password' => $pw,
                'password_confirmation' => $pw,
            ]))->assertSessionHasNoErrors();
            $this->assertDatabaseHas('users', ['email' => "u$i@example.com"]);
        }
    }

    // 6 ─ mismatch
    public function test_mismatched_passwords_show_confirmation_error_and_create_no_user(): void
    {
        $response = $this->submit($this->payload(['password_confirmation' => 'Different123!']));

        $response->assertSessionHasErrors(['password']);
        $this->assertSame(0, User::count());
        $this->assertGuest();
    }

    // Password policy: backend default minimum is 8; 7 chars rejected, client mirrors 8.
    public function test_short_password_is_rejected(): void
    {
        $this->submit($this->payload(['password' => 'Ab1!xyz', 'password_confirmation' => 'Ab1!xyz']))
            ->assertSessionHasErrors('password');
        $this->assertSame(0, User::count());
    }

    // 7 ─ rendered markup: names, unique ids, each toggle targets its own input
    public function test_register_form_markup_wires_each_toggle_to_its_own_input(): void
    {
        $html = $this->get('/register')->assertOk()->getContent();
        $xp = $this->xpath($html);

        $pw = $xp->query("//input[@name='password']");
        $conf = $xp->query("//input[@name='password_confirmation']");
        $this->assertSame(1, $pw->length);
        $this->assertSame(1, $conf->length);
        $this->assertSame('password', $pw->item(0)->getAttribute('id'));
        $this->assertSame('password_confirmation', $conf->item(0)->getAttribute('id'));
        $this->assertSame('password', $pw->item(0)->getAttribute('type'));
        $this->assertSame('password', $conf->item(0)->getAttribute('type'));
        $this->assertFalse($pw->item(0)->hasAttribute('value'));
        $this->assertFalse($conf->item(0)->hasAttribute('value'));

        // No duplicate ids anywhere on the page.
        $ids = [];
        foreach ($xp->query('//*[@id]') as $node) {
            $ids[] = $node->getAttribute('id');
        }
        $this->assertSame($ids, array_values(array_unique($ids)), 'Duplicate element ids found');

        // Each toggle is inside the same wrapper as, and targets, its own input.
        foreach (['password', 'password_confirmation'] as $id) {
            $btns = $xp->query("//div[contains(@class,'password-field')][input[@id='$id']]/button[@data-pw-toggle]");
            $this->assertSame(1, $btns->length);
            $btn = $btns->item(0);
            $this->assertSame($id, $btn->getAttribute('data-pw-toggle'));
            $this->assertSame($id, $btn->getAttribute('aria-controls'));
            $this->assertSame('button', $btn->getAttribute('type'));
            $this->assertFalse($btn->hasAttribute('name'), 'Toggle must not submit a value');
            $this->assertFalse($btn->hasAttribute('id') && $btn->getAttribute('id') === $id);
        }

        // Only these form controls submit values (no stray hidden/duplicate password inputs).
        $names = [];
        foreach ($xp->query("//form[@id='register-form']//*[self::input or self::button or self::select or self::textarea][@name]") as $n) {
            $names[] = $n->getAttribute('name');
        }
        sort($names);
        $this->assertSame(['_token', 'email', 'name', 'password', 'password_confirmation'], $names);
    }

    // 7b ─ toggle JS must only flip the input type (value-neutral), by source inspection
    public function test_toggle_script_never_touches_input_values(): void
    {
        $js = file_get_contents(public_path('js/password-toggle.js'));
        $this->assertStringContainsString('input.type =', $js);
        $this->assertDoesNotMatchRegularExpression('/\.value\b/', $js);
        $this->assertDoesNotMatchRegularExpression('/\.(val|trim)\s*\(/', $js);

        $auth = file_get_contents(public_path('js/auth.js'));
        // auth.js may normalise the email only; it must never assign a password value.
        $this->assertDoesNotMatchRegularExpression('/password[^\n]*\.(value|val)\s*(=|\()/', $auth);
    }

    // 8 ─ several invalid fields at once
    public function test_multiple_invalid_fields_are_all_reported_together(): void
    {
        $response = $this->submit([
            'name' => str_repeat('a', 256),
            'email' => 'bad-email',
            'password' => 'short',
            'password_confirmation' => 'other',
        ]);

        $response->assertSessionHasErrors(['name', 'email', 'password']);
        $this->assertSame(0, User::count());
    }

    // 9 ─ role
    public function test_public_registration_assigns_exactly_the_user_role(): void
    {
        $this->submit($this->payload());

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame(['user'], $user->getRoleNames()->all());
        $this->assertFalse($user->hasRole('owner'));
    }

    // 10 ─ privilege escalation
    public function test_injected_privileged_fields_are_ignored(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $owner->assignRole('owner');

        $this->submit($this->payload([
            'role' => 'owner',
            'roles' => ['owner'],
            'permissions' => ['manage-users'],
            'is_active' => 0,
            'id' => 9999,
            'email_verified_at' => '2000-01-01 00:00:00',
        ]))->assertSessionHasNoErrors();

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame(['user'], $user->getRoleNames()->all());
        $this->assertNotSame(9999, $user->id);
        $this->assertTrue($user->is_active);
        $this->assertNull($user->email_verified_at);
        $this->assertSame(1, User::role('owner')->count());
    }

    // 11 ─ owner-only routes
    public function test_owner_only_routes_are_forbidden_for_newly_registered_user_and_guests(): void
    {
        $get = ['owner.dashboard', 'owner.users.index', 'owner.users.create', 'owner.analytics',
            'owner.settings.edit', 'owner.profile.edit'];

        foreach ($get as $name) {
            $this->get(route($name))->assertRedirect(route('login'));
        }
        $this->post(route('owner.users.store'), [])->assertRedirect(route('login'));

        $this->submit($this->payload());
        $this->assertAuthenticated();

        foreach ($get as $name) {
            $this->get(route($name))->assertForbidden();
        }
        $this->post(route('owner.users.store'), [
            'name' => 'X', 'email' => 'x@example.com',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!', 'role' => 'owner',
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'x@example.com']);
    }

    // 12 ─ login normalisation
    public function test_login_accepts_mixed_case_and_padded_email(): void
    {
        User::factory()->create(['email' => 'login@example.com', 'password' => Hash::make('Password123!')]);

        $this->post('/login', ['email' => '  LOGIN@Example.COM ', 'password' => 'Password123!'])
            ->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    }

    public function test_login_with_wrong_password_still_fails(): void
    {
        User::factory()->create(['email' => 'login@example.com', 'password' => Hash::make('Password123!')]);

        $this->from('/login')->post('/login', ['email' => 'LOGIN@example.com', 'password' => 'wrong'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_login_throttle_key_uses_the_normalised_email(): void
    {
        User::factory()->create(['email' => 'throttle@example.com', 'password' => Hash::make('Password123!')]);
        RateLimiter::clear('throttle@example.com|127.0.0.1');

        foreach (range(1, 5) as $i) {
            $this->from('/login')->post('/login', ['email' => ' THROTTLE@Example.com ', 'password' => 'bad']);
        }

        // Plain lowercase attempt shares the same bucket and is locked out.
        $this->from('/login')->post('/login', ['email' => 'throttle@example.com', 'password' => 'Password123!'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertTrue(RateLimiter::tooManyAttempts('throttle@example.com|127.0.0.1', 5));
    }

    // 13 ─ success flash
    public function test_successful_registration_shows_success_message_on_dashboard(): void
    {
        $this->post('/register', $this->payload())
            ->assertRedirect(route('user.dashboard'))
            ->assertSessionHas('status', 'Your account has been created. Welcome to DocuLite!');
    }

    public function test_flash_message_is_rendered_by_the_dashboard_after_registration(): void
    {
        $this->followingRedirects()
            ->post('/register', $this->payload())
            ->assertSee('Your account has been created. Welcome to DocuLite!')
            ->assertSee('dash-flash is-success', false);
    }

    // 14 ─ regression guard: no stop-on-first-failure
    public function test_register_request_does_not_stop_on_first_failure(): void
    {
        $request = new \App\Http\Requests\Auth\RegisterRequest();
        $this->assertNotContains('bail', collect($request->rules())->flatten()->all());

        $r = new \ReflectionClass($request);
        $prop = $r->getProperty('stopOnFirstFailure');
        $prop->setAccessible(true);
        $this->assertFalse($prop->getValue($request));
    }

    // Client-side rules (jQuery Validation) are present and mirror the backend.
    public function test_client_validation_script_contains_expected_rules(): void
    {
        $js = file_get_contents(public_path('js/auth.js'));

        $this->assertStringContainsString("name: { required: true, maxlength: 255 }", $js);
        $this->assertStringContainsString("email: { required: true, email: true, maxlength: 255 }", $js);
        $this->assertStringContainsString("password: { required: true, minlength: 8 }", $js);
        $this->assertStringContainsString("equalTo: '#password'", $js);
        $this->assertStringContainsString('focusInvalid: false', $js);
        $this->assertStringContainsString('form.submit()', $js);

        $html = $this->get('/register')->getContent();
        $this->assertStringContainsString('novalidate', $html);
        $this->assertStringContainsString('js/auth.js', $html);
        $this->assertStringContainsString('data-processing-text', $html);
        $this->assertStringContainsString('autocapitalize="none"', $html);
    }

    private function xpath(string $html): DOMXPath
    {
        libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        return new DOMXPath($doc);
    }
}
