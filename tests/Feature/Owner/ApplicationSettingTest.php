<?php

namespace Tests\Feature\Owner;

use App\Models\ApplicationSetting;
use App\Models\User;
use App\Services\SettingsService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ApplicationSettingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Cache::forget(SettingsService::CACHE_KEY);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['password' => Hash::make('Password123!')]);
        $user->assignRole($role);

        return $user;
    }

    private function conversionPayload(array $over = []): array
    {
        return array_merge([
            'word_to_pdf_max_kb'     => 25600,
            'pdf_to_word_max_kb'     => 25600,
            'image_to_pdf_max_kb'    => 10240,
            'image_to_pdf_max_count' => 20,
            'qr_max_length'          => 2000,
        ], $over);
    }

    // ── Access control ──────────────────────────────────────────────────

    public function test_owner_can_view_settings_page(): void
    {
        $this->actingAs($this->makeUser('owner'))
            ->get(route('owner.settings.edit'))
            ->assertOk()
            ->assertSee('Application Settings')
            ->assertSee('Conversion Settings')
            ->assertSee('System Information');
    }

    public function test_owner_sidebar_links_to_settings(): void
    {
        $this->actingAs($this->makeUser('owner'))
            ->get(route('owner.dashboard'))
            ->assertSee(route('owner.settings.edit'), false);
    }

    public function test_regular_user_gets_403_everywhere(): void
    {
        $this->actingAs($this->makeUser('user'));

        $this->get(route('owner.settings.edit'))->assertForbidden();
        $this->patch(route('owner.settings.general'), ['app_name' => 'X'])->assertForbidden();
        $this->post(route('owner.settings.branding'))->assertForbidden();
        $this->patch(route('owner.settings.conversion'), $this->conversionPayload())->assertForbidden();
        $this->assertSame(0, ApplicationSetting::count());
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('owner.settings.edit'))->assertRedirect(route('login'));
        $this->patch(route('owner.settings.general'), [])->assertRedirect(route('login'));
        $this->post(route('owner.settings.branding'), [])->assertRedirect(route('login'));
        $this->patch(route('owner.settings.conversion'), [])->assertRedirect(route('login'));
    }

    // ── General ─────────────────────────────────────────────────────────

    public function test_general_settings_save_and_flash(): void
    {
        $owner = $this->makeUser('owner');

        $this->actingAs($owner)->patch(route('owner.settings.general'), [
            'app_name'         => 'Acme Docs',
            'tagline'          => 'We convert',
            'support_email'    => 'help@example.com',
            'support_phone'    => '+1 555 0100',
            'footer_copyright' => '(c) Acme',
        ])->assertRedirect(route('owner.settings.edit'))
          ->assertSessionHas('status');

        $s = app(SettingsService::class);
        $this->assertSame('Acme Docs', $s->get('app_name'));
        $this->assertSame('help@example.com', $s->get('support_email'));
        $this->assertSame(5, ApplicationSetting::count());
    }

    public function test_invalid_email_and_missing_name_rejected(): void
    {
        $this->actingAs($this->makeUser('owner'))
            ->patch(route('owner.settings.general'), ['app_name' => 'A', 'support_email' => 'nope'])
            ->assertSessionHasErrors('support_email');

        $this->patch(route('owner.settings.general'), ['app_name' => ''])
            ->assertSessionHasErrors('app_name');

        $this->assertSame(0, ApplicationSetting::count());
    }

    public function test_empty_optional_field_clears_value(): void
    {
        $this->actingAs($this->makeUser('owner'));
        $this->patch(route('owner.settings.general'), ['app_name' => 'A', 'support_phone' => '123']);
        $this->patch(route('owner.settings.general'), ['app_name' => 'A', 'support_phone' => '']);

        $this->assertNull(app(SettingsService::class)->get('support_phone'));
    }

    public function test_saved_values_prefill_form(): void
    {
        ApplicationSetting::create(['key' => 'app_name', 'value' => 'Prefilled Name', 'type' => 'string']);
        ApplicationSetting::create(['key' => 'word_to_pdf_max_kb', 'value' => '777', 'type' => 'integer']);

        $this->actingAs($this->makeUser('owner'))
            ->get(route('owner.settings.edit'))
            ->assertSee('value="Prefilled Name"', false)
            ->assertSee('value="777"', false);
    }

    public function test_missing_settings_fall_back_to_defaults(): void
    {
        $this->actingAs($this->makeUser('owner'))
            ->get(route('owner.settings.edit'))
            ->assertOk()
            ->assertSee('value="DocuLite"', false)
            ->assertSee('value="25600"', false)
            ->assertSee('value="10240"', false);

        $s = app(SettingsService::class);
        $this->assertSame(25600, $s->int('word_to_pdf_max_kb'));
        $this->assertSame(20, $s->int('image_to_pdf_max_count'));
    }

    // ── Conversion validation ───────────────────────────────────────────

    public function test_conversion_settings_validation(): void
    {
        $this->actingAs($this->makeUser('owner'));

        foreach ([0, -5, 51201, 'abc', '1.5'] as $bad) {
            $this->patch(route('owner.settings.conversion'), $this->conversionPayload(['word_to_pdf_max_kb' => $bad]))
                ->assertSessionHasErrors('word_to_pdf_max_kb');
        }
        $this->patch(route('owner.settings.conversion'), $this->conversionPayload(['image_to_pdf_max_count' => 21]))
            ->assertSessionHasErrors('image_to_pdf_max_count');
        $this->patch(route('owner.settings.conversion'), $this->conversionPayload(['qr_max_length' => 10001]))
            ->assertSessionHasErrors('qr_max_length');
        $this->assertSame(0, ApplicationSetting::count());

        $this->patch(route('owner.settings.conversion'), $this->conversionPayload(['word_to_pdf_max_kb' => 100]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');
        $this->assertSame(100, app(SettingsService::class)->int('word_to_pdf_max_kb'));
    }

    // ── System info ─────────────────────────────────────────────────────

    public function test_system_info_shows_whitelist_and_no_secrets(): void
    {
        config([
            'database.connections.mysql.password' => 'SUPER-SECRET-DB-PW-123',
            'mail.mailers.smtp.password'          => 'SUPER-SECRET-MAIL-PW-456',
        ]);

        $html = $this->actingAs($this->makeUser('owner'))
            ->get(route('owner.settings.edit'))
            ->assertOk()
            ->assertSee(PHP_VERSION)
            ->assertSee(app()->version())
            ->assertSee(app()->environment())
            ->assertSee('Operational')
            ->assertDontSee('SUPER-SECRET-DB-PW-123')
            ->assertDontSee('SUPER-SECRET-MAIL-PW-456');

        $key = (string) config('app.key');
        $this->assertNotSame('', $key);
        $html->assertDontSee($key, false);
    }

    // ── Cache / service ─────────────────────────────────────────────────

    public function test_cache_is_invalidated_after_update(): void
    {
        $s = app(SettingsService::class);
        $this->assertSame('DocuLite', $s->get('app_name')); // primes cache/memo

        $this->actingAs($this->makeUser('owner'))
            ->patch(route('owner.settings.general'), ['app_name' => 'Fresh Name']);

        $this->assertSame('Fresh Name', $s->get('app_name'));
        $this->assertSame('Fresh Name', app(SettingsService::class)->get('app_name'));
        $this->assertArrayHasKey('app_name', Cache::get(SettingsService::CACHE_KEY, ['app_name' => 1]));
    }

    public function test_service_set_many_ignores_unknown_keys_and_avoids_duplicates(): void
    {
        $s = app(SettingsService::class);
        $s->setMany(['app_name' => 'A', 'evil_key' => 'x']);
        $s->set('app_name', 'B');

        $this->assertSame(1, ApplicationSetting::count());
        $this->assertSame('B', $s->get('app_name'));
    }

    public function test_missing_table_falls_back_to_defaults(): void
    {
        Schema::drop('application_settings');
        Cache::forget(SettingsService::CACHE_KEY);

        $s = new SettingsService();
        $this->assertSame('DocuLite', $s->get('app_name'));
        $this->assertSame(25600, $s->int('word_to_pdf_max_kb'));
    }
}
