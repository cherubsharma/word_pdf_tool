<?php

namespace Tests\Feature;

use App\Models\ConversionHistory;
use App\Models\User;
use App\Services\UserDashboardService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserDashboardTest extends TestCase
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

    private function makeRow(?int $userId, array $attrs = []): ConversionHistory
    {
        $createdAt = $attrs['created_at'] ?? null;
        unset($attrs['created_at']);

        $row = new ConversionHistory(array_merge([
            'tool'              => 'word_to_pdf',
            'status'            => 'completed',
            'original_filename' => 'file.docx',
            'output_filename'   => 'file.pdf',
            'file_size'         => 1000,
            'output_size'       => 900,
            'duration_ms'       => 120,
        ], $attrs));
        $row->user_id = $userId;
        if ($createdAt) {
            $row->created_at = $createdAt;
        }
        $row->save();

        return $row;
    }

    // ── Access control ─────────────────────────────────────────────────

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('user.dashboard'))->assertRedirect(route('login'));
    }

    public function test_owner_gets_403_on_user_dashboard(): void
    {
        $this->actingAs($this->makeUser('owner'))->get(route('user.dashboard'))->assertForbidden();
    }

    public function test_user_gets_403_on_owner_routes(): void
    {
        $user = $this->makeUser('user');

        foreach ([
            'owner.dashboard', 'owner.analytics', 'owner.users.index',
            'owner.settings.edit', 'owner.conversion-history', 'owner.profile.edit',
        ] as $name) {
            $this->actingAs($user)->get(route($name))->assertForbidden();
        }
    }

    public function test_inactive_user_is_redirected_to_login(): void
    {
        $user = $this->makeUser('user', ['is_active' => false]);

        $this->actingAs($user)->get(route('user.dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    // ── Overview ───────────────────────────────────────────────────────

    public function test_zero_state(): void
    {
        $user = $this->makeUser('user', ['name' => 'Zed Zero']);

        $response = $this->actingAs($user)->get(route('user.dashboard'));

        $response->assertOk();
        $response->assertSee('Welcome, Zed Zero');
        $response->assertSee('N/A');
        $response->assertSee('No conversions yet.');
        $response->assertSee('No completed or failed conversions in the last 30 days.');
        $response->assertDontSee('in progress');
        $response->assertDontSee('id="ud-hatch"', false);
    }

    public function test_stats_math_and_in_progress_note(): void
    {
        $user = $this->makeUser('user');
        foreach (['completed', 'completed', 'completed', 'failed', 'processing'] as $s) {
            $this->makeRow($user->id, ['status' => $s]);
        }

        $stats = app(UserDashboardService::class)->overview($user->id);

        $this->assertSame(5, $stats['total']);
        $this->assertSame(3, $stats['completed']);
        $this->assertSame(1, $stats['failed']);
        $this->assertSame(1, $stats['in_progress']);
        $this->assertSame(60.0, $stats['success_rate']);

        $response = $this->actingAs($user)->get(route('user.dashboard'));
        $response->assertOk();
        $response->assertSee('60%');
        $response->assertSee('1 in progress');
    }

    public function test_no_in_progress_note_when_all_finished(): void
    {
        $user = $this->makeUser('user');
        $this->makeRow($user->id, ['status' => 'completed']);
        $this->makeRow($user->id, ['status' => 'failed']);

        $this->actingAs($user)->get(route('user.dashboard'))
            ->assertOk()->assertDontSee('in progress')->assertSee('50%');
    }

    public function test_null_user_rows_are_never_counted(): void
    {
        $user = $this->makeUser('user');
        $this->makeRow(null, ['status' => 'completed']);
        $this->makeRow(null, ['status' => 'failed']);
        $this->makeRow($user->id, ['status' => 'completed']);

        $svc = app(UserDashboardService::class);
        $this->assertSame(1, $svc->overview($user->id)['total']);
        $this->assertCount(1, $svc->recent($user->id));
        $this->assertSame(1, $svc->trend($user->id)['total']);
    }

    // ── Privacy ────────────────────────────────────────────────────────

    public function test_two_user_isolation(): void
    {
        $a = $this->makeUser('user', ['name' => 'Alice Alpha', 'email' => 'alice@example.com']);
        $b = $this->makeUser('user', ['name' => 'Bob Beta', 'email' => 'bob@example.com']);

        $this->makeRow($a->id, ['original_filename' => 'alice-secret.docx', 'output_filename' => 'alice-secret.pdf']);
        foreach (range(1, 4) as $i) {
            $this->makeRow($b->id, ['status' => 'failed', 'original_filename' => 'bob-secret.docx', 'error_message' => 'bob-error-text']);
        }

        $svc = app(UserDashboardService::class);
        $this->assertSame(1, $svc->overview($a->id)['total']);
        $this->assertSame(4, $svc->overview($b->id)['total']);

        $response = $this->actingAs($a)->get(route('user.dashboard'));
        $response->assertOk();
        $response->assertSee('alice@example.com');
        $response->assertDontSee('Bob Beta');
        $response->assertDontSee('bob@example.com');
        $response->assertDontSee('bob-secret');
        $response->assertDontSee('bob-error-text');

        $response = $this->actingAs($b)->get(route('user.dashboard'));
        $response->assertDontSee('Alice Alpha');
        $response->assertDontSee('alice@example.com');
        $response->assertDontSee('alice-secret');
    }

    public function test_query_string_cannot_change_the_user(): void
    {
        $a = $this->makeUser('user', ['name' => 'Alice Alpha', 'email' => 'alice@example.com']);
        $b = $this->makeUser('user', ['name' => 'Bob Beta', 'email' => 'bob@example.com']);
        $this->makeRow($a->id);
        foreach (range(1, 3) as $i) {
            $this->makeRow($b->id);
        }

        $plain = $this->actingAs($a)->get(route('user.dashboard'));
        foreach (["?user_id={$b->id}", "?user={$b->id}", "?id={$b->id}&email=bob@example.com"] as $qs) {
            $response = $this->actingAs($a)->get(route('user.dashboard') . $qs);
            $response->assertOk();
            $response->assertDontSee('Bob Beta');
            $response->assertDontSee('bob@example.com');
            $this->assertSame($this->statsOf($plain->getContent()), $this->statsOf($response->getContent()));
        }
    }

    /** Extract the rendered stat values so two responses can be compared. */
    private function statsOf(string $html): string
    {
        preg_match_all('/dash-stat-value">([^<]*)</', $html, $m);

        return implode('|', $m[1]);
    }

    public function test_page_has_no_filenames_error_messages_or_secrets(): void
    {
        $user = $this->makeUser('user', ['name' => 'Cara Case']);
        $this->makeRow($user->id, [
            'status'            => 'failed',
            'original_filename' => 'quarterly-report.docx',
            'output_filename'   => 'quarterly-report-out.pdf',
            'error_message'     => 'Conversion exploded badly',
        ]);

        $response = $this->actingAs($user)->get(route('user.dashboard'));

        $response->assertOk();
        $response->assertDontSee('quarterly-report');
        $response->assertDontSee('Conversion exploded badly');
        $response->assertDontSee($user->password);
        $response->assertDontSee('remember_token');
    }

    public function test_recent_rows_are_selected_with_only_four_columns(): void
    {
        $user = $this->makeUser('user');
        $this->makeRow($user->id, ['error_message' => 'x-hidden-x']);

        $row = app(UserDashboardService::class)->recent($user->id)->first();

        $this->assertEqualsCanonicalizing(['id', 'tool', 'status', 'created_at'], array_keys($row->getAttributes()));
    }

    // ── Recent activity ────────────────────────────────────────────────

    public function test_recent_activity_newest_first_capped_at_eight_with_history_link(): void
    {
        $user = $this->makeUser('user');
        foreach (range(1, 12) as $i) {
            $this->makeRow($user->id, [
                'tool'       => $i === 12 ? 'qr_generator' : 'word_to_pdf',
                'created_at' => now()->subMinutes(100 - $i),
            ]);
        }

        $recent = app(UserDashboardService::class)->recent($user->id);
        $this->assertCount(8, $recent);
        $this->assertSame('qr_generator', $recent->first()->tool);
        $this->assertTrue($recent->first()->created_at->gte($recent->last()->created_at));

        $response = $this->actingAs($user)->get(route('user.dashboard'));
        $response->assertSee('QR Generator');
        $response->assertSee('Completed');
        $response->assertSee($recent->first()->created_at->format('Y-m-d H:i'));
        $response->assertSee('href="' . route('user.conversion-history') . '"', false);
    }

    // ── Trend ──────────────────────────────────────────────────────────

    public function test_trend_boundaries_and_zero_fill(): void
    {
        $user = $this->makeUser('user');
        $this->makeRow($user->id, ['created_at' => now()->subDays(29)->startOfDay()]);          // included
        $this->makeRow($user->id, ['created_at' => now()->subDays(30)->endOfDay()->subSecond()]); // excluded
        $this->makeRow($user->id, ['created_at' => now()->subDays(40), 'status' => 'failed']);   // excluded
        $this->makeRow($user->id, ['created_at' => now(), 'status' => 'failed']);                 // today

        $trend = app(UserDashboardService::class)->trend($user->id);

        $this->assertCount(30, $trend['buckets']);
        $this->assertSame(now()->subDays(29)->format('Y-m-d'), $trend['buckets'][0]['date']);
        $this->assertSame(now()->format('Y-m-d'), $trend['buckets'][29]['date']);
        $this->assertSame(1, $trend['buckets'][0]['completed']);
        $this->assertSame(1, $trend['buckets'][29]['failed']);
        $this->assertSame(0, $trend['buckets'][15]['completed']);
        $this->assertSame(2, $trend['total']);
        $this->assertSame(1, $trend['max']);
    }

    public function test_trend_only_counts_own_rows(): void
    {
        $a = $this->makeUser('user');
        $b = $this->makeUser('user');
        $this->makeRow($a->id, ['created_at' => now()]);
        $this->makeRow($b->id, ['created_at' => now()]);
        $this->makeRow($b->id, ['created_at' => now()]);

        $this->assertSame(1, app(UserDashboardService::class)->trend($a->id)['total']);
    }

    public function test_svg_chart_and_table_fallback_without_chart_library(): void
    {
        $user = $this->makeUser('user');
        $this->makeRow($user->id, ['created_at' => now()]);

        $response = $this->actingAs($user)->get(route('user.dashboard'));

        $response->assertOk();
        $response->assertSee('aria-labelledby="ud-chart-t ud-chart-d"', false);
        $response->assertSee('id="ud-hatch"', false);
        $response->assertSee('<caption class="an-sr">', false);
        $html = $response->getContent();
        // The only external script allowed is the layout's pinned SweetAlert2 (logout confirmation)
        // plus the local shared password-toggle script.
        $this->assertStringNotContainsString('<script src', str_replace([
            '<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11.14.5/dist/sweetalert2.all.min.js">',
            '<script src="' . asset('js/password-toggle.js') . '">',
        ], '', $html));
        $this->assertDoesNotMatchRegularExpression('/chart\.js|apexcharts|highcharts|d3\.js/i', $html);
    }

    // ── Quick access + account ─────────────────────────────────────────

    public function test_quick_access_links_open_each_tab(): void
    {
        $user = $this->makeUser('user');

        $response = $this->actingAs($user)->get(route('user.dashboard'));

        foreach ([
            'word-to-pdf' => 'Word to PDF',
            'pdf-to-word' => 'PDF to Word',
            'image-to-pdf' => 'Image to PDF',
            'qr-generator' => 'QR Generator',
        ] as $tab => $label) {
            $response->assertSee('href="' . url('/') . '#' . $tab . '"', false);
            $response->assertSee($label);
        }
    }

    public function test_account_panel_shows_own_details_and_links(): void
    {
        $user = $this->makeUser('user', ['name' => 'Dana Doe', 'email' => 'dana@example.com']);

        $response = $this->actingAs($user)->get(route('user.dashboard'));

        $response->assertSee('Dana Doe');
        $response->assertSee('dana@example.com');
        $response->assertSee('href="' . route('user.profile.edit') . '"', false);
        $response->assertDontSee('My Profile (Soon)');
        $response->assertSee('href="' . route('user.conversion-history') . '"', false);
        $response->assertDontSee($user->password);
    }
}
