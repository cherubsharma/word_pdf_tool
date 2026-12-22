<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HomepageAccountMenuTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeUser(string $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'password' => Hash::make('Password123!')]);
        $user->assignRole($role);

        return $user;
    }

    public function test_guest_sees_my_account_linking_to_login_only(): void
    {
        $res = $this->get('/');
        $res->assertOk();
        $res->assertSee('<a class="nav-auth-link" href="' . route('login') . '">Login</a>', false);
        $res->assertDontSee('My Account');
        $res->assertDontSee('My Dashboard');
        $res->assertDontSee('Owner Dashboard');
        $res->assertDontSee('action="' . route('logout') . '"', false);
        $res->assertDontSee('acct-trigger');
        $res->assertDontSee('Are you sure?', false);

        $this->get(route('login'))->assertOk();
    }

    public function test_normal_user_sees_name_and_my_dashboard(): void
    {
        $user = $this->makeUser('user', 'Cherub Sharma');
        $res = $this->actingAs($user)->get('/');
        $res->assertOk();
        $res->assertSee('Cherub Sharma');
        $res->assertSee('href="' . route('user.dashboard') . '"', false);
        $res->assertSee('My Dashboard');
        $res->assertSee('<form method="POST" action="' . route('logout') . '">', false);
        $res->assertSee('name="_token"', false);
        $res->assertDontSee('My Account');
        $res->assertDontSee('Owner Dashboard');

        $this->actingAs($user)->get(route('user.dashboard'))->assertOk();
    }

    public function test_owner_sees_name_and_owner_dashboard(): void
    {
        $owner = $this->makeUser('owner', 'Olivia Owner');
        $res = $this->actingAs($owner)->get('/');
        $res->assertOk();
        $res->assertSee('Olivia Owner');
        $res->assertSee('href="' . route('owner.dashboard') . '"', false);
        $res->assertSee('Owner Dashboard');
        $res->assertSee('action="' . route('logout') . '"', false);
        $res->assertDontSee('My Dashboard');
        $res->assertDontSee('My Account');

        $this->actingAs($owner)->get(route('owner.dashboard'))->assertOk();
    }

    public function test_name_is_escaped_and_long_name_has_title_and_ellipsis_markup(): void
    {
        $xss = $this->makeUser('user', '<script>alert(1)</script>');
        $html = $this->actingAs($xss)->get('/')->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);

        $long = str_repeat('Verylongname ', 12);
        $u2 = $this->makeUser('user', trim($long));
        $res = $this->actingAs($u2)->get('/');
        $res->assertSee('title="' . trim($long) . '"', false);
        $res->assertSee('<span class="acct-name">' . trim($long) . '</span>', false);
    }

    public function test_navigation_and_converter_tabs_preserved_for_guest_and_auth(): void
    {
        $user = $this->makeUser('user', 'Nav Tester');
        foreach ([$this->get('/'), $this->actingAs($user)->get('/')] as $res) {
            $res->assertOk();
            $res->assertSee('<a href="#tools">Tools</a>', false);
            $res->assertSee('<a href="#pricing">Pricing</a>', false);
            $res->assertSee('<a href="#about">About</a>', false);
            $res->assertSee('<a class="header-link" href="#tools">Get started', false);
            $res->assertSee('id="tab-word-to-pdf"', false);
            $res->assertSee('id="tab-pdf-to-word"', false);
            $res->assertSee('id="tab-image-to-pdf"', false);
            $res->assertSee('id="tab-qr-generator"', false);
        }
    }

    public function test_sweetalert_loaded_once_and_logout_script_only_for_authenticated(): void
    {
        $user = $this->makeUser('user', 'Swal Tester');
        $html = $this->actingAs($user)->get('/')->getContent();
        $this->assertSame(1, substr_count($html, 'sweetalert2'));
        $this->assertSame(1, substr_count($html, 'Are you sure?'));
        $this->assertSame(1, substr_count($html, 'You will be logged out of your DocuLite account.'));
        $this->assertSame(1, substr_count($html, 'Yes, log out'));
        // One logout-confirm block: the bind-once guard is read once and set once.
        $this->assertSame(2, substr_count($html, 'form.dataset.logoutBound'));

        $dash = $this->actingAs($user)->get(route('user.dashboard'))->getContent();
        $this->assertSame(1, substr_count($dash, 'sweetalert2@11.14.5'));
        $this->assertSame(1, substr_count($dash, 'Are you sure?'));
        $this->assertSame(1, substr_count($dash, 'Yes, log out'));
    }

    public function test_dropdown_accessibility_markup(): void
    {
        $res = $this->actingAs($this->makeUser('user', 'A11y User'))->get('/');
        $res->assertSee('aria-haspopup="menu"', false);
        $res->assertSee('aria-expanded="false"', false);
        $res->assertSee('aria-controls="acct-dropdown"', false);
        $res->assertSee('id="acct-dropdown" role="menu"', false);
        $res->assertSee('role="menuitem" href="' . route('user.dashboard') . '"', false);
        $res->assertSee('class="acct-item acct-item--logout" role="menuitem"', false);
    }

    public function test_logout_end_to_end_returns_to_guest_homepage(): void
    {
        $user = $this->makeUser('user', 'Logout Person');
        $this->actingAs($user)->post(route('logout'))->assertRedirect();
        $this->assertGuest();

        $res = $this->get('/');
        $res->assertOk();
        $res->assertSee('>Login</a>', false);
        $res->assertDontSee('My Account');
        $res->assertDontSee('Logout Person');
    }
}
