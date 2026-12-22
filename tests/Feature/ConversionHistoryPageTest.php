<?php

namespace Tests\Feature;

use App\Models\ConversionHistory;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ConversionHistoryPageTest extends TestCase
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

    /**
     * Create a history row with explicit (non-mass-assigned) user attribution.
     */
    private function makeRow(?int $userId, array $attrs = []): ConversionHistory
    {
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
        $row->save();

        return $row;
    }

    // ── Access control ─────────────────────────────────────────────────

    public function test_owner_sees_all_rows_from_multiple_users(): void
    {
        $owner = $this->makeUser('owner');
        $alice = $this->makeUser('user', ['name' => 'Alice', 'email' => 'alice@example.com']);
        $bob   = $this->makeUser('user', ['name' => 'Bob', 'email' => 'bob@example.com']);

        $this->makeRow($alice->id, ['original_filename' => 'alice-doc.docx']);
        $this->makeRow($bob->id, ['original_filename' => 'bob-doc.docx']);

        $response = $this->actingAs($owner)->get(route('owner.conversion-history'));

        $response->assertOk();
        $response->assertSee('alice@example.com');
        $response->assertSee('bob@example.com');
        $response->assertSee('alice-doc.docx');
        $response->assertSee('bob-doc.docx');
    }

    public function test_regular_user_gets_403_on_owner_page(): void
    {
        $user = $this->makeUser('user');

        $this->actingAs($user)
            ->get(route('owner.conversion-history'))
            ->assertForbidden();
    }

    public function test_guest_is_redirected_from_owner_page(): void
    {
        $this->get(route('owner.conversion-history'))
            ->assertRedirect(route('login'));
    }

    public function test_guest_is_redirected_from_user_page(): void
    {
        $this->get(route('user.conversion-history'))
            ->assertRedirect(route('login'));
    }

    // ── User scoping ────────────────────────────────────────────────────

    public function test_user_sees_only_their_own_rows(): void
    {
        $alice = $this->makeUser('user', ['name' => 'Alice', 'email' => 'alice@example.com']);
        $bob   = $this->makeUser('user', ['name' => 'Bob', 'email' => 'bob@example.com']);

        $this->makeRow($alice->id, ['original_filename' => 'alice-secret.docx']);
        $this->makeRow($bob->id, ['original_filename' => 'bob-secret.docx']);

        $response = $this->actingAs($alice)->get(route('user.conversion-history'));

        $response->assertOk();
        $response->assertSee('alice-secret.docx');
        $response->assertDontSee('bob-secret.docx');
    }

    public function test_user_cannot_read_another_users_history_via_request_param(): void
    {
        $alice = $this->makeUser('user', ['name' => 'Alice']);
        $bob   = $this->makeUser('user', ['name' => 'Bob']);

        $this->makeRow($alice->id, ['original_filename' => 'alice-only.docx']);
        $this->makeRow($bob->id, ['original_filename' => 'bob-only.docx']);

        // Attempt to override attribution via query params — must be ignored.
        $response = $this->actingAs($alice)->get(route('user.conversion-history', [
            'user_id' => $bob->id,
            'user'    => $bob->id,
        ]));

        $response->assertOk();
        $response->assertSee('alice-only.docx');
        $response->assertDontSee('bob-only.docx');
    }

    public function test_user_empty_state_renders_for_new_user(): void
    {
        $user = $this->makeUser('user');

        $this->actingAs($user)
            ->get(route('user.conversion-history'))
            ->assertOk()
            // Blade escapes the apostrophe to &#039; — match the rendered text.
            ->assertSee('You haven', false)
            ->assertSee('converted anything yet.', false);
    }

    // ── Owner filters ────────────────────────────────────────────────────

    public function test_owner_search_by_user_name_and_email_narrows_results(): void
    {
        $owner = $this->makeUser('owner');
        $alice = $this->makeUser('user', ['name' => 'Alice Wonder', 'email' => 'alice@example.com']);
        $bob   = $this->makeUser('user', ['name' => 'Bob Builder', 'email' => 'bob@example.com']);

        $this->makeRow($alice->id, ['original_filename' => 'alice-doc.docx']);
        $this->makeRow($bob->id, ['original_filename' => 'bob-doc.docx']);

        $byName = $this->actingAs($owner)->get(route('owner.conversion-history', ['q' => 'Alice']));
        $byName->assertOk();
        $byName->assertSee('alice-doc.docx');
        $byName->assertDontSee('bob-doc.docx');

        $byEmail = $this->actingAs($owner)->get(route('owner.conversion-history', ['q' => 'bob@example.com']));
        $byEmail->assertOk();
        $byEmail->assertSee('bob-doc.docx');
        $byEmail->assertDontSee('alice-doc.docx');
    }

    public function test_owner_tool_filter_narrows_results(): void
    {
        $owner = $this->makeUser('owner');
        $user  = $this->makeUser('user');

        $this->makeRow($user->id, ['tool' => 'word_to_pdf', 'original_filename' => 'word-row.docx']);
        $this->makeRow($user->id, ['tool' => 'image_to_pdf', 'original_filename' => 'image-row-file.png']);

        $response = $this->actingAs($owner)->get(route('owner.conversion-history', ['tool' => 'word_to_pdf']));

        $response->assertOk();
        // The word row's filename is present; the image row's filename is not.
        // (Tool labels appear in the filter dropdown, so filenames are the
        // reliable discriminator for which rows are actually listed.)
        $response->assertSee('word-row.docx');
        $response->assertDontSee('image-row-file.png');
    }

    public function test_owner_status_filter_narrows_results(): void
    {
        $owner = $this->makeUser('owner');
        $user  = $this->makeUser('user');

        $this->makeRow($user->id, ['status' => 'completed', 'original_filename' => 'done.docx']);
        $this->makeRow($user->id, ['status' => 'failed', 'original_filename' => 'broke.docx']);

        $response = $this->actingAs($owner)->get(route('owner.conversion-history', ['status' => 'failed']));

        $response->assertOk();
        $response->assertSee('broke.docx');
        $response->assertDontSee('done.docx');
    }

    public function test_owner_date_range_filter_narrows_results(): void
    {
        $owner = $this->makeUser('owner');
        $user  = $this->makeUser('user');

        $old = $this->makeRow($user->id, ['original_filename' => 'old-row.docx']);
        $old->forceFill(['created_at' => now()->subDays(10)])->save();

        $new = $this->makeRow($user->id, ['original_filename' => 'new-row.docx']);
        $new->forceFill(['created_at' => now()])->save();

        $response = $this->actingAs($owner)->get(route('owner.conversion-history', [
            'date_from' => now()->subDay()->toDateString(),
        ]));

        $response->assertOk();
        $response->assertSee('new-row.docx');
        $response->assertDontSee('old-row.docx');
    }

    public function test_owner_pagination_preserves_filter_query_string(): void
    {
        $owner = $this->makeUser('owner');
        $alice = $this->makeUser('user', ['name' => 'Alice Wonder', 'email' => 'alice@example.com']);

        // 20 rows for Alice so results span more than one page (15 per page).
        for ($i = 0; $i < 20; $i++) {
            $this->makeRow($alice->id, ['original_filename' => "alice-{$i}.docx"]);
        }

        $response = $this->actingAs($owner)->get(route('owner.conversion-history', ['q' => 'Alice']));

        $response->assertOk();
        $response->assertSee('q=Alice', false);
    }

    // ── Statistics ─────────────────────────────────────────────────────

    public function test_owner_stats_reflect_real_aggregates(): void
    {
        $owner = $this->makeUser('owner');
        $user  = $this->makeUser('user');

        $this->makeRow($user->id, ['tool' => 'word_to_pdf', 'status' => 'completed']);
        $this->makeRow($user->id, ['tool' => 'word_to_pdf', 'status' => 'failed']);
        $this->makeRow($user->id, ['tool' => 'image_to_pdf', 'status' => 'processing']);
        $this->makeRow($user->id, ['tool' => 'qr_generator', 'status' => 'completed']);

        $response = $this->actingAs($owner)->get(route('owner.conversion-history'));

        $response->assertOk();
        $response->assertViewHas('stats', function ($stats) {
            return $stats['total'] === 4
                && $stats['completed'] === 2
                && $stats['failed'] === 1
                && $stats['pending_processing'] === 1
                && $stats['tools']['word_to_pdf'] === 2
                && $stats['tools']['image_to_pdf'] === 1
                && $stats['tools']['qr_generator'] === 1
                && $stats['tools']['pdf_to_word'] === 0;
        });
    }

    public function test_user_stats_scoped_to_auth_user(): void
    {
        $alice = $this->makeUser('user');
        $bob   = $this->makeUser('user');

        $this->makeRow($alice->id, ['tool' => 'word_to_pdf', 'status' => 'completed']);
        $this->makeRow($alice->id, ['tool' => 'qr_generator', 'status' => 'completed']);
        $this->makeRow($alice->id, ['tool' => 'pdf_to_word', 'status' => 'failed']);
        // Bob's rows must not count toward Alice's stats.
        $this->makeRow($bob->id, ['tool' => 'word_to_pdf', 'status' => 'completed']);

        $response = $this->actingAs($alice)->get(route('user.conversion-history'));

        $response->assertOk();
        $response->assertViewHas('stats', function ($stats) {
            return $stats['total'] === 3
                && $stats['completed'] === 2
                && $stats['failed'] === 1
                && $stats['tools']['word_to_pdf'] === 1
                && $stats['tools']['qr_generator'] === 1
                && $stats['tools']['pdf_to_word'] === 1;
        });
    }

    // ── FK / deletion ────────────────────────────────────────────────────

    public function test_deleting_a_user_preserves_history_and_nulls_user_id(): void
    {
        $owner = $this->makeUser('owner');
        $second = $this->makeUser('owner'); // so last-owner guard isn't the blocker
        $target = $this->makeUser('user', ['name' => 'Target']);

        $row = $this->makeRow($target->id, ['original_filename' => 'target-doc.docx']);

        // Delete via the owner destroy flow.
        $this->actingAs($owner)
            ->delete(route('owner.users.destroy', $target))
            ->assertSessionHas('success');

        $this->assertNull(User::find($target->id));

        $fresh = ConversionHistory::find($row->id);
        $this->assertNotNull($fresh, 'History row must survive user deletion.');
        $this->assertNull($fresh->user_id, 'user_id must be nulled on delete.');
    }
}
