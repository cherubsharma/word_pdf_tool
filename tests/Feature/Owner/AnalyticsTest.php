<?php

namespace Tests\Feature\Owner;

use App\Models\ConversionHistory;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Carbon::setTestNow(Carbon::parse('2025-06-15 12:00:00'));

        $this->owner = User::factory()->create(['name' => 'Olivia Owner']);
        $this->owner->assignRole('owner');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function row(?User $user, string $tool, string $status, string $at, array $extra = []): ConversionHistory
    {
        $h = new ConversionHistory(array_merge(['tool' => $tool, 'status' => $status], $extra));
        $h->user_id = $user?->id;
        $h->created_at = Carbon::parse($at);
        $h->updated_at = Carbon::parse($at);
        $h->save();

        return $h;
    }

    private function member(string $name = 'Member', array $attrs = []): User
    {
        $u = User::factory()->create(array_merge(['name' => $name], $attrs));
        $u->assignRole('user');

        return $u;
    }

    private function page(string $query = '')
    {
        return $this->actingAs($this->owner)->get(route('owner.analytics') . $query);
    }

    // ── Authorization ──────────────────────────────────────────────────
    public function test_owner_can_access(): void
    {
        $this->page()->assertOk()->assertSee('Analytics')->assertViewIs('dashboard.analytics.index');
    }

    public function test_normal_user_gets_403(): void
    {
        $this->actingAs($this->member())->get(route('owner.analytics'))->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('owner.analytics'))->assertRedirect(route('login'));
    }

    // ── Overview ───────────────────────────────────────────────────────
    public function test_all_time_overview_counts_and_ignores_range(): void
    {
        $u = $this->member();
        $this->row($u, 'word_to_pdf', 'completed', '2025-06-14 10:00:00');
        $this->row($u, 'word_to_pdf', 'completed', '2025-06-14 11:00:00');
        $this->row($u, 'pdf_to_word', 'failed', '2024-01-01 10:00:00');
        $this->row($u, 'image_to_pdf', 'processing', '2024-01-02 10:00:00');
        $this->row($u, 'qr_generator', 'pending', '2024-01-03 10:00:00');

        $o = $this->page('?range=last_7_days')->assertOk()->viewData('overview');

        $this->assertSame(5, $o['total']);
        $this->assertSame(2, $o['completed']);
        $this->assertSame(1, $o['failed']);
        $this->assertSame(1, $o['pending']);
        $this->assertSame(1, $o['processing']);
        $this->assertSame(40.0, $o['success_rate']);
    }

    // ── Presets / custom / boundaries ─────────────────────────────────
    public function test_last_7_days_boundaries(): void
    {
        $u = $this->member();
        // now = 2025-06-15; window = 2025-06-09 00:00:00 .. 2025-06-15 23:59:59
        $this->row($u, 'word_to_pdf', 'completed', '2025-06-09 00:00:00');
        $this->row($u, 'word_to_pdf', 'completed', '2025-06-15 23:59:59');
        $this->row($u, 'word_to_pdf', 'completed', '2025-06-08 23:59:59');
        $this->row($u, 'word_to_pdf', 'completed', '2025-06-16 00:00:00');

        $trend = $this->page('?range=last_7_days')->viewData('trend');

        $this->assertSame(2, $trend['total']);
        $this->assertCount(7, $trend['buckets']);
        $this->assertSame(1, $trend['buckets'][0]['completed']);
        $this->assertSame(1, $trend['buckets'][6]['completed']);
    }

    public function test_default_is_last_30_days(): void
    {
        $u = $this->member();
        $this->row($u, 'word_to_pdf', 'completed', '2025-05-17 00:00:00'); // first day
        $this->row($u, 'word_to_pdf', 'completed', '2025-05-16 23:59:59'); // outside

        $res = $this->page()->assertOk()->assertSee('Last 30 days');
        $this->assertSame('last_30_days', $res->viewData('range')['key']);
        $this->assertSame(1, $res->viewData('trend')['total']);
        $this->assertCount(30, $res->viewData('trend')['buckets']);
    }

    public function test_last_90_days_and_this_year(): void
    {
        $u = $this->member();
        $this->row($u, 'word_to_pdf', 'completed', '2025-03-18 00:00:00'); // 90-day start
        $this->row($u, 'word_to_pdf', 'failed', '2025-03-17 23:59:59');
        $this->row($u, 'word_to_pdf', 'completed', '2025-01-01 00:00:00');
        $this->row($u, 'word_to_pdf', 'completed', '2024-12-31 23:59:59');

        $this->assertSame(1, $this->page('?range=last_90_days')->viewData('trend')['total']);

        $year = $this->page('?range=this_year')->viewData('trend');
        $this->assertSame(3, $year['total']);
        $this->assertSame('weekly', $year['granularity']);
    }

    public function test_custom_range_is_inclusive(): void
    {
        $u = $this->member();
        $this->row($u, 'pdf_to_word', 'completed', '2025-06-01 00:00:00');
        $this->row($u, 'pdf_to_word', 'failed', '2025-06-03 23:59:59');
        $this->row($u, 'pdf_to_word', 'completed', '2025-05-31 23:59:59');
        $this->row($u, 'pdf_to_word', 'completed', '2025-06-04 00:00:00');

        $res = $this->page('?range=custom&start_date=2025-06-01&end_date=2025-06-03')->assertOk();
        $trend = $res->viewData('trend');

        $this->assertSame(2, $trend['total']);
        $this->assertCount(3, $trend['buckets']);
        $this->assertSame(1, $trend['buckets'][0]['completed']);
        $this->assertSame(1, $trend['buckets'][2]['failed']);
        $res->assertSee('Custom range');
    }

    public function test_trend_zero_fills_days(): void
    {
        $this->row($this->member(), 'word_to_pdf', 'completed', '2025-06-15 08:00:00');
        $b = $this->page('?range=last_7_days')->viewData('trend')['buckets'];

        $this->assertSame(0, $b[0]['completed']);
        $this->assertSame(1, $b[6]['completed']);
    }

    // ── Tool-wise ──────────────────────────────────────────────────────
    public function test_tool_stats(): void
    {
        $u = $this->member();
        $this->row($u, 'word_to_pdf', 'completed', '2025-06-10 10:00:00');
        $this->row($u, 'word_to_pdf', 'completed', '2025-06-10 10:00:00');
        $this->row($u, 'word_to_pdf', 'completed', '2025-06-10 10:00:00');
        $this->row($u, 'word_to_pdf', 'failed', '2025-06-10 10:00:00');
        $this->row($u, 'qr_generator', 'completed', '2025-06-10 10:00:00');
        $this->row($u, 'image_to_pdf', 'failed', '2025-06-10 10:00:00');
        $this->row($u, 'image_to_pdf', 'failed', '2024-01-10 10:00:00'); // outside range

        $res = $this->page()->assertOk();
        $t = $res->viewData('tools');

        $this->assertSame(['word_to_pdf', 'pdf_to_word', 'image_to_pdf', 'qr_generator'], array_keys($t));
        $this->assertSame(4, $t['word_to_pdf']['total']);
        $this->assertSame(3, $t['word_to_pdf']['completed']);
        $this->assertSame(1, $t['word_to_pdf']['failed']);
        $this->assertSame(75.0, $t['word_to_pdf']['success_rate']);
        $this->assertSame(0, $t['pdf_to_word']['total']);
        $this->assertSame(0.0, $t['pdf_to_word']['success_rate']);
        $this->assertSame(1, $t['image_to_pdf']['total']);
        $this->assertSame(0.0, $t['image_to_pdf']['success_rate']);
        $this->assertSame(100.0, $t['qr_generator']['success_rate']);
        $res->assertSee('Word to PDF')->assertSee('PDF to Word')->assertSee('Image to PDF')->assertSee('QR Generator');
    }

    // ── Success rate ───────────────────────────────────────────────────
    public function test_success_rate_values(): void
    {
        $u = $this->member();
        foreach (['completed', 'completed', 'completed', 'failed'] as $s) {
            $this->row($u, 'word_to_pdf', $s, '2025-06-10 10:00:00');
        }
        $this->assertSame(75.0, $this->page()->viewData('overview')['success_rate']);
        $this->page()->assertSee('75%');
    }

    public function test_success_rate_zero_total_has_no_error(): void
    {
        $res = $this->page()->assertOk();
        $this->assertSame(0.0, $res->viewData('overview')['success_rate']);
        $res->assertSee('N/A');
    }

    // ── Users ──────────────────────────────────────────────────────────
    public function test_top_users_order_tiebreak_and_limit(): void
    {
        $a = $this->member('Alice');
        $b = $this->member('Bob');
        $c = $this->member('Carol');
        $d = $this->member('Dave');
        $e = $this->member('Eve');
        $f = $this->member('Frank');
        $big = $this->member('Zed');

        foreach ([[$big, 5], [$c, 2], [$a, 2], [$b, 2], [$d, 1], [$e, 1], [$f, 1]] as [$user, $count]) {
            for ($i = 0; $i < $count; $i++) {
                $this->row($user, 'word_to_pdf', 'completed', '2025-06-10 10:00:00');
            }
        }
        $this->row(null, 'word_to_pdf', 'completed', '2025-06-10 10:00:00'); // deleted user excluded
        $this->row($f, 'word_to_pdf', 'completed', '2024-01-01 10:00:00'); // outside range

        $top = $this->page()->viewData('topUsers');

        $this->assertCount(5, $top);
        $this->assertSame(['Zed', 'Alice', 'Bob', 'Carol', 'Dave'], $top->pluck('name')->all());
        $this->assertSame([5, 2, 2, 2, 1], $top->pluck('conversions')->map(fn ($v) => (int) $v)->all());
    }

    public function test_top_users_html_has_no_sensitive_data(): void
    {
        $u = $this->member('Alice', ['email' => 'alice@example.test']);
        $this->row($u, 'word_to_pdf', 'completed', '2025-06-10 10:00:00');

        $res = $this->page()->assertOk()->assertSee('alice@example.test');
        $html = $res->getContent();
        $this->assertStringNotContainsString($u->password, $html);
        $this->assertStringNotContainsString('remember_token', $html);
    }

    public function test_user_stats(): void
    {
        $active = $this->member('Active');
        $this->member('Inactive', ['is_active' => false]);
        $this->row($active, 'word_to_pdf', 'completed', '2025-06-10 10:00:00');
        $this->row($active, 'pdf_to_word', 'completed', '2025-06-11 10:00:00');
        $this->row(null, 'pdf_to_word', 'completed', '2025-06-11 10:00:00');

        $s = $this->page()->viewData('users');

        $this->assertSame(3, $s['registered']); // owner + 2
        $this->assertSame(2, $s['active']);
        $this->assertSame(1, $s['with_conversions']);
    }

    // ── Empty state ────────────────────────────────────────────────────
    public function test_empty_database_zero_state(): void
    {
        $res = $this->page()->assertOk()
            ->assertSee('No conversions have been recorded yet.')
            ->assertSee('No completed or failed conversions in this date range.')
            ->assertSee('No user activity in this date range.')
            ->assertSee('No conversion activity yet.');

        $o = $res->viewData('overview');
        $this->assertSame(0, $o['total']);
        $this->assertSame(0, $o['completed']);
        $this->assertCount(0, $res->viewData('topUsers'));
        $this->assertSame(0, $res->viewData('users')['with_conversions']);
    }

    // ── Invalid input ──────────────────────────────────────────────────
    #[DataProvider('invalidQueries')]
    public function test_invalid_input_redirects_with_errors_and_default_data(string $query): void
    {
        $this->row($this->member(), 'word_to_pdf', 'completed', '2025-06-10 10:00:00');

        $this->page($query)->assertRedirect(route('owner.analytics'))->assertSessionHasErrors();

        $this->followingRedirects()->actingAs($this->owner)->get(route('owner.analytics') . $query)
            ->assertOk()
            ->assertSee('Last 30 days');
    }

    public static function invalidQueries(): array
    {
        return [
            'bad format'      => ['?range=custom&start_date=15/06/2025&end_date=2025-06-16'],
            'impossible date' => ['?range=custom&start_date=2025-02-30&end_date=2025-03-01'],
            'start after end' => ['?range=custom&start_date=2025-06-10&end_date=2025-06-01'],
            'too large span'  => ['?range=custom&start_date=2024-01-01&end_date=2025-06-10'],
            'unknown preset'  => ['?range=last_1000_years'],
            'future end'      => ['?range=custom&start_date=2025-06-01&end_date=2025-06-16'],
            'custom missing'  => ['?range=custom'],
            'array input'     => ['?range[]=x'],
        ];
    }

    public function test_max_span_366_days_is_allowed(): void
    {
        $this->page('?range=custom&start_date=2024-06-15&end_date=2025-06-15')->assertOk(); // 366 days inclusive
        $this->page('?range=custom&start_date=2024-06-14&end_date=2025-06-15')->assertSessionHasErrors(); // 367
    }

    public function test_end_today_is_allowed(): void
    {
        $this->page('?range=custom&start_date=2025-06-15&end_date=2025-06-15')->assertOk()->assertSessionHasNoErrors();
    }

    // ── Recent activity ────────────────────────────────────────────────
    public function test_recent_limit_order_and_no_sensitive_fields(): void
    {
        $u = $this->member('Rita');
        for ($i = 1; $i <= 12; $i++) {
            $this->row($u, 'word_to_pdf', 'completed', sprintf('2025-06-%02d 10:00:00', $i), [
                'original_filename' => "secret-doc-{$i}.docx",
                'output_filename'   => "secret-out-{$i}.pdf",
                'error_message'     => "boom-trace-{$i}",
            ]);
        }
        $this->row(null, 'qr_generator', 'completed', '2025-06-14 09:00:00');

        $res = $this->page()->assertOk();
        $recent = $res->viewData('recent');

        $this->assertCount(10, $recent);
        $this->assertSame('qr_generator', $recent->first()->tool);
        $res->assertSee('Deleted user');
        $html = $res->getContent();
        $this->assertStringNotContainsString('secret-doc', $html);
        $this->assertStringNotContainsString('secret-out', $html);
        $this->assertStringNotContainsString('boom-trace', $html);
        $this->assertArrayNotHasKey('original_filename', $recent->first()->getAttributes());
        $this->assertArrayNotHasKey('error_message', $recent->first()->getAttributes());
    }

    // ── HTML ───────────────────────────────────────────────────────────
    public function test_html_labels_and_navigation(): void
    {
        $u = $this->member();
        $this->row($u, 'word_to_pdf', 'completed', '2025-06-10 10:00:00');

        $res = $this->page()->assertOk()
            ->assertSee('All time')
            ->assertSee('Selected range')
            ->assertSee('Total conversions')
            ->assertSee('Success rate')
            ->assertSee('Top 5 users by conversions')
            ->assertSee('Recent conversion activity');
        $html = $res->getContent();

        $this->assertMatchesRegularExpression(
            '/<a class="dash-nav-link is-active" href="' . preg_quote(route('owner.analytics'), '/') . '">Analytics<\/a>/',
            $html
        );
        $this->assertDoesNotMatchRegularExpression('/Analytics\s*<span class="dash-soon">/', $html);
        $this->assertStringNotContainsString('dash-soon', $html);
    }
}
