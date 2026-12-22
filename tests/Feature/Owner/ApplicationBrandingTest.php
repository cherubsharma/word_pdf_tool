<?php

namespace Tests\Feature\Owner;

use App\Models\User;
use App\Services\SettingsService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ApplicationBrandingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Cache::forget(SettingsService::CACHE_KEY);
        Storage::fake('public');

        $this->owner = User::factory()->create(['password' => Hash::make('Password123!')]);
        $this->owner->assignRole('owner');
        $this->actingAs($this->owner);
    }

    public function test_logo_upload_stores_relative_path(): void
    {
        $this->post(route('owner.settings.branding'), [
            'logo' => UploadedFile::fake()->image('my logo.png', 100, 100),
        ])->assertRedirect(route('owner.settings.edit'))->assertSessionHas('status');

        $path = app(SettingsService::class)->get('logo_path');
        $this->assertStringStartsWith('branding/', $path);
        $this->assertStringNotContainsString('..', $path);
        $this->assertStringNotContainsString('my logo', $path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_favicon_png_accepted_and_ico_accepted(): void
    {
        $this->post(route('owner.settings.branding'), [
            'favicon' => UploadedFile::fake()->image('f.png', 32, 32),
        ])->assertSessionHasNoErrors();
        Storage::disk('public')->assertExists(app(SettingsService::class)->get('favicon_path'));

        $this->post(route('owner.settings.branding'), [
            'favicon' => UploadedFile::fake()->create('favicon.ico', 4, 'image/x-icon'),
        ])->assertSessionHasNoErrors();
    }

    public function test_invalid_and_oversize_uploads_rejected(): void
    {
        $this->post(route('owner.settings.branding'), [
            'logo' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain'),
        ])->assertSessionHasErrors('logo');

        $this->post(route('owner.settings.branding'), [
            'logo' => UploadedFile::fake()->create('big.png', 2049, 'image/png'),
        ])->assertSessionHasErrors('logo');

        $this->post(route('owner.settings.branding'), [
            'favicon' => UploadedFile::fake()->create('big.png', 2049, 'image/png'),
        ])->assertSessionHasErrors('favicon');

        $this->post(route('owner.settings.branding'), [
            'favicon' => UploadedFile::fake()->create('x.pdf', 5, 'application/pdf'),
        ])->assertSessionHasErrors('favicon');

        $this->assertNull(app(SettingsService::class)->get('logo_path'));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_replacing_logo_deletes_old_file_only_after_success(): void
    {
        $this->post(route('owner.settings.branding'), ['logo' => UploadedFile::fake()->image('a.png')]);
        $old = app(SettingsService::class)->get('logo_path');

        $this->post(route('owner.settings.branding'), ['logo' => UploadedFile::fake()->image('b.png')]);
        $new = app(SettingsService::class)->get('logo_path');

        $this->assertNotSame($old, $new);
        Storage::disk('public')->assertMissing($old);
        Storage::disk('public')->assertExists($new);
    }

    public function test_failed_db_update_keeps_old_branding_and_cleans_new_file(): void
    {
        $this->post(route('owner.settings.branding'), ['logo' => UploadedFile::fake()->image('a.png')]);
        $settings = app(SettingsService::class);
        $old = $settings->get('logo_path');
        Storage::disk('public')->assertExists($old);

        // Simulate the DB write failing after the new file has been stored.
        $this->app->instance(SettingsService::class, new class extends SettingsService {
            public function setMany(array $values, array $types = []): void
            {
                throw new \RuntimeException('db down');
            }
        });

        $this->post(route('owner.settings.branding'), ['logo' => UploadedFile::fake()->image('b.png')])
            ->assertRedirect(route('owner.settings.edit'))
            ->assertSessionHas('error');

        Storage::disk('public')->assertExists($old);
        $this->assertSame([$old], Storage::disk('public')->allFiles());
        $this->assertSame($old, (new SettingsService())->get('logo_path'));
    }
}
