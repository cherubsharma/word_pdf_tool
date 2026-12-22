<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PasswordToggleCoverageTest extends TestCase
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

    /** @return array<string, array{0: string, 1: int}> */
    public static function pages(): array
    {
        return [
            'login'         => ['login', 1],
            'register'      => ['register', 2],
            'user profile'  => ['user.profile', 3],
            'owner profile' => ['owner.profile', 3],
            'users create'  => ['owner.users.create', 2],
            'users edit'    => ['owner.users.edit', 2],
        ];
    }

    private function fetch(string $key): string
    {
        $owner = $this->makeUser('owner');

        return match ($key) {
            'login'              => $this->get(route('login'))->assertOk()->getContent(),
            'register'           => $this->get(route('register'))->assertOk()->getContent(),
            'user.profile'       => $this->actingAs($this->makeUser('user'))->get(route('user.profile.edit'))->assertOk()->getContent(),
            'owner.profile'      => $this->actingAs($owner)->get(route('owner.profile.edit'))->assertOk()->getContent(),
            'owner.users.create' => $this->actingAs($owner)->get(route('owner.users.create'))->assertOk()->getContent(),
            'owner.users.edit'   => $this->actingAs($owner)->get(route('owner.users.edit', $this->makeUser('user')))->assertOk()->getContent(),
        };
    }

    #[DataProvider('pages')]
    public function test_every_password_input_has_an_accessible_toggle(string $key, int $expected): void
    {
        $html = $this->fetch($key);

        $dom = new DOMDocument();
        @$dom->loadHTML($html);
        $xp = new DOMXPath($dom);

        $inputs = $xp->query('//input[@type="password"]');
        $this->assertSame($expected, $inputs->length, 'password input count');

        $buttons = $xp->query('//button[@data-pw-toggle]');
        $this->assertSame($inputs->length, $buttons->length, 'every password input needs one toggle');

        $ids = [];
        foreach ($inputs as $input) {
            $id = $input->getAttribute('id');
            $this->assertNotSame('', $id);
            $this->assertNotContains($id, $ids, 'duplicate input id');
            $ids[] = $id;

            $this->assertSame(1, $xp->query('//*[@id="' . $id . '"]')->length, 'id unique on page');
            $this->assertFalse($input->hasAttribute('value'), 'password must never render a value');
            $this->assertStringContainsString('password-field', $input->parentNode->getAttribute('class'));

            $btn = $xp->query('following-sibling::button[@data-pw-toggle][1]', $input)->item(0);
            $this->assertNotNull($btn, "toggle follows #{$id}");
            $this->assertSame('button', $btn->getAttribute('type'));
            $this->assertSame('Show password', $btn->getAttribute('aria-label'));
            $this->assertSame('false', $btn->getAttribute('aria-pressed'));
            $this->assertSame($id, $btn->getAttribute('aria-controls'));
            $this->assertSame($id, $btn->getAttribute('data-pw-toggle'));
            $this->assertFalse($btn->hasAttribute('name'));
        }

        $this->assertSame(1, substr_count($html, 'js/password-toggle.js'), 'shared script included once');
        $this->assertStringNotContainsString('dash-password-toggle', $html);
    }
}
