<?php

namespace Tests\Feature\Owner;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserDeleteConfirmationTest extends TestCase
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

    private function deleteFormHtml(string $html, User $target): ?string
    {
        if (preg_match(
            '#<form\s[^>]*action="' . preg_quote(route('owner.users.destroy', $target), '#') . '"[^>]*>.*?</form>#s',
            $html,
            $m
        )) {
            return $m[0];
        }

        return null;
    }

    private function deleteScriptBlock(string $html): string
    {
        $this->assertSame(1, preg_match(
            '#<script>\s*\(function \(\) \{\s*if \(window\.__dlDeleteConfirmBound\).*?</script>#s',
            $html,
            $m
        ));

        return $m[0];
    }

    public function test_delete_form_markup(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user');

        $html = $this->actingAs($owner)->get(route('owner.users.index'))->assertOk()->getContent();
        $form = $this->deleteFormHtml($html, $target);

        $this->assertNotNull($form);
        $this->assertStringContainsString('data-delete-confirm', $form);
        $this->assertStringContainsString('method="POST"', $form);
        $this->assertStringContainsString('name="_method" value="DELETE"', $form);
        $this->assertStringContainsString(route('owner.users.destroy', $target), $form);
        $this->assertStringContainsString('name="_token"', $form);
        $this->assertMatchesRegularExpression('#>\s*Delete\s*</button>#', $form);
        $this->assertStringNotContainsString('onsubmit', $form);
        $this->assertStringNotContainsString('confirm(', $form);
    }

    public function test_page_contains_dialog_strings_and_handler_source(): void
    {
        $owner = $this->makeUser('owner');
        $this->makeUser('user');

        $res = $this->actingAs($owner)->get(route('owner.users.index'))->assertOk();
        foreach (['Delete User?', 'Are you sure you want to delete this user? This action cannot be undone.', 'Yes, delete', 'Cancel'] as $s) {
            $res->assertSee($s, false);
        }

        $html = $res->getContent();
        $this->assertSame(1, substr_count($html, '<script src="https://cdn.jsdelivr.net/npm/sweetalert2'));

        $block = $this->deleteScriptBlock($html);
        $this->assertStringContainsString('isConfirmed', $block);
        $this->assertStringContainsString('Swal.isVisible', $block);
        $this->assertStringContainsString('focusCancel: true', $block);
        $this->assertStringContainsString('#c0504d', $block);
        $this->assertSame(1, substr_count($block, 'window.__dlDeleteConfirmBound = true'));
        $this->assertSame(1, substr_count($block, "addEventListener('submit'"));
        // form.submit() lives only in sendDeleteForm, which is reached only from the isConfirmed branch (or the confirm fallback).
        $this->assertSame(1, substr_count($block, 'form.submit()'));
        // Exactly two call sites: the window.confirm fallback and the isConfirmed branch.
        $this->assertSame(2, substr_count($block, 'sendDeleteForm(form, trigger);'));
        $this->assertMatchesRegularExpression('#if \(!result\.isConfirmed[^}]*\{ return; \}\s*sendDeleteForm\(form, trigger\);#', $block);
    }

    public function test_owner_deletes_normal_user_and_sees_flash_and_repeat_is_404(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user');

        $this->actingAs($owner)
            ->delete(route('owner.users.destroy', $target))
            ->assertRedirect(route('owner.users.index'))
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('users', ['id' => $target->id]);

        $this->actingAs($owner)->get(route('owner.users.index'))->assertOk()->assertSee('has been deleted', false);

        $this->actingAs($owner)->delete(route('owner.users.destroy', $target->id))->assertNotFound();
    }

    public function test_get_index_never_deletes(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user');

        $this->actingAs($owner)->get(route('owner.users.index'))->assertOk();
        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    public function test_self_and_last_owner_guards_and_no_delete_form_for_self(): void
    {
        $owner = $this->makeUser('owner');

        $html = $this->actingAs($owner)->get(route('owner.users.index'))->assertOk()->getContent();
        $this->assertNull($this->deleteFormHtml($html, $owner));
        $this->assertStringContainsString('This is you', $html);

        $this->actingAs($owner)
            ->delete(route('owner.users.destroy', $owner))
            ->assertSessionHas('error');
        $this->assertDatabaseHas('users', ['id' => $owner->id]);
        $this->assertSame(1, User::role('owner')->count());
    }

    public function test_unauthorized_cannot_delete(): void
    {
        $target = $this->makeUser('user');
        $regular = $this->makeUser('user');

        $this->actingAs($regular)->delete(route('owner.users.destroy', $target))->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $target->id]);

        auth()->logout();
        $this->delete(route('owner.users.destroy', $target))->assertRedirect(route('login'));
        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    public function test_status_confirmation_still_present(): void
    {
        $owner = $this->makeUser('owner');
        $target = $this->makeUser('user');

        $html = $this->actingAs($owner)->get(route('owner.users.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-status-action="deactivate"', $html);
        $this->assertSame(1, substr_count($html, 'window.__dlStatusConfirmBound = true'));
        $this->assertSame(1, substr_count($html, 'window.__dlDeleteConfirmBound = true'));
        $this->assertDatabaseHas('users', ['id' => $target->id, 'is_active' => true]);
    }
}
