<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class LogoutConfirmationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['password' => Hash::make('Password123!')]);
        $user->assignRole($role);

        return $user;
    }

    public static function roles(): array
    {
        return [
            'owner' => ['owner', 'owner.dashboard'],
            'user'  => ['user', 'user.dashboard'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('roles')]
    public function test_dashboard_has_logout_form_and_confirmation_script(string $role, string $dash): void
    {
        $res = $this->actingAs($this->makeUser($role))->get(route($dash));
        $res->assertOk();
        $html = $res->getContent();

        $this->assertMatchesRegularExpression(
            '#<form method="POST" action="' . preg_quote(route('logout'), '#') . '">\s*<input type="hidden" name="_token"#',
            $html
        );
        $this->assertSame(1, substr_count($html, 'sweetalert2@11.14.5'));
        $res->assertSee('Are you sure?', false);
        $res->assertSee('You will be logged out of your DocuLite account.', false);
        $res->assertSee('Yes, log out', false);
        $res->assertSee("cancelButtonText: 'Cancel'", false);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('roles')]
    public function test_logout_post_ends_session_and_dashboard_requires_login(string $role, string $dash): void
    {
        $user = $this->makeUser($role);

        $this->actingAs($user)->post(route('logout'))->assertRedirect();
        $this->assertGuest();
        $this->get(route($dash))->assertRedirect(route('login'));
    }

    public function test_logout_get_is_not_allowed(): void
    {
        $this->actingAs($this->makeUser('user'))->get(route('logout'))->assertStatus(405);
    }

    public function test_authenticated_dashboard_is_not_publicly_cacheable(): void
    {
        $res = $this->actingAs($this->makeUser('user'))->get(route('user.dashboard'));
        $cc = (string) $res->headers->get('Cache-Control');
        fwrite(STDERR, "\nCache-Control: {$cc}\n");
        $this->assertStringContainsString('private', $cc);
        $this->assertStringNotContainsString('public', $cc);
    }
}
