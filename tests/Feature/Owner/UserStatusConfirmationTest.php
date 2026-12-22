<?php

namespace Tests\Feature\Owner;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserStatusConfirmationTest extends TestCase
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

    private function statusFormHtml(string $html, User $target): string
    {
        $this->assertSame(1, preg_match(
            '#<form\s[^>]*action="' . preg_quote(route('owner.users.status', $target), '#') . '"[^>]*>.*?</form>#s',
            $html,
            $m
        ));

        return $m[0];
    }

    public function test_active_user_row_has_deactivate_form(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user');

        $html = $this->actingAs($owner)->get(route('owner.users.index'))->assertOk()->getContent();
        $form = $this->statusFormHtml($html, $target);

        $this->assertStringContainsString('data-status-action="deactivate"', $form);
        $this->assertStringContainsString('method="POST"', $form);
        $this->assertStringContainsString('name="_token"', $form);
        $this->assertStringContainsString('name="_method" value="PATCH"', $form);
        $this->assertMatchesRegularExpression('#>\s*Deactivate\s*</button>#', $form);
        $this->assertStringNotContainsString('onsubmit', $form);
        $this->assertStringNotContainsString('Reactivate', $html);
    }

    public function test_inactive_user_row_has_activate_form(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['is_active' => false]);

        $html = $this->actingAs($owner)->get(route('owner.users.index'))->assertOk()->getContent();
        $form = $this->statusFormHtml($html, $target);

        $this->assertStringContainsString('data-status-action="activate"', $form);
        $this->assertMatchesRegularExpression('#>\s*Activate\s*</button>#', $form);
        $this->assertStringNotContainsString('onsubmit', $form);
        $this->assertStringNotContainsString('Reactivate', $html);
    }

    public function test_page_contains_dialog_strings_and_single_swal_script(): void
    {
        $owner = $this->makeUser('owner');
        $this->makeUser('user');

        $res = $this->actingAs($owner)->get(route('owner.users.index'))->assertOk();
        foreach ([
            'Deactivate User?', 'Are you sure you want to deactivate this user?', 'Yes, Deactivate',
            'Activate User?', 'Are you sure you want to activate this user?', 'Yes, Activate', 'Cancel',
        ] as $s) {
            $res->assertSee($s, false);
        }

        $html = $res->getContent();
        $this->assertSame(1, substr_count($html, 'sweetalert2@11.14.5'));
        $this->assertSame(1, substr_count($html, '<script src="https://cdn.jsdelivr.net/npm/sweetalert2'));
    }

    public function test_handler_script_has_guards_and_binds_once(): void
    {
        $owner = $this->makeUser('owner');
        $html = $this->actingAs($owner)->get(route('owner.users.index'))->getContent();

        $start = strpos($html, 'window.__dlStatusConfirmBound');
        $this->assertNotFalse($start);
        $block = substr($html, $start, strpos($html, '</script>', $start) - $start);

        $this->assertStringContainsString('isConfirmed', $block);
        $this->assertStringContainsString('Swal.isVisible()', $block);
        $this->assertStringContainsString("typeof window.Swal === 'undefined'", $block);
        $this->assertStringContainsString("'#3478f6'", $block);
        $this->assertStringContainsString("'#6b7280'", $block);
        $this->assertSame(1, substr_count($html, 'window.__dlStatusConfirmBound = true'));
        $this->assertSame(1, substr_count($block, "addEventListener('submit'"));
        // submit() is only reached through sendStatusForm, called from confirm paths.
        $this->assertSame(1, substr_count($block, 'form.submit()'));
        // one definition + fallback-confirm call + isConfirmed call
        $this->assertSame(3, substr_count($block, 'sendStatusForm(form)'));
    }

    public function test_status_toggle_end_to_end_with_flash(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user', ['name' => 'Toggle Me']);

        $this->actingAs($owner)->get(route('owner.users.index'));
        $this->assertTrue($target->fresh()->is_active, 'GET alone changes nothing');

        $this->actingAs($owner)->patch(route('owner.users.status', $target))
            ->assertRedirect(route('owner.users.index'))
            ->assertSessionHas('success');
        $this->assertFalse($target->fresh()->is_active);

        $this->actingAs($owner)->followingRedirects()
            ->patch(route('owner.users.status', $target))
            ->assertSee("Toggle Me&#039;s account has been activated.", false);
        $this->assertTrue($target->fresh()->is_active);
    }

    public function test_unauthorized_cannot_change_status(): void
    {
        $actor = $this->makeUser('user');
        $target = $this->makeUser('user');

        $this->actingAs($actor)->patch(route('owner.users.status', $target))->assertForbidden();
        $this->assertTrue($target->fresh()->is_active);

        $this->app['auth']->forgetGuards();
        $this->patch(route('owner.users.status', $target))->assertRedirect(route('login'));
        $this->assertTrue($target->fresh()->is_active);
    }
}
