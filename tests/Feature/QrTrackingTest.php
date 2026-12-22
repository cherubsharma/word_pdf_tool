<?php

namespace Tests\Feature;

use App\Models\ConversionHistory;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class QrTrackingTest extends TestCase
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

    public function test_guest_post_is_rejected_and_creates_no_row(): void
    {
        $response = $this->postJson(route('qr.track'));

        // The auth middleware rejects XHR with 401 JSON.
        $response->assertStatus(401);
        $this->assertSame(0, ConversionHistory::count());
    }

    public function test_guest_html_post_is_redirected_to_login(): void
    {
        $response = $this->post(route('qr.track'));

        $response->assertRedirect(route('login'));
        $this->assertSame(0, ConversionHistory::count());
    }

    public function test_authed_post_creates_one_completed_qr_row(): void
    {
        $user = $this->makeUser('user');

        $response = $this->actingAs($user)->postJson(route('qr.track'));

        $response->assertStatus(200)->assertJson(['ok' => true]);
        $this->assertSame(1, ConversionHistory::count());

        $row = ConversionHistory::first();
        $this->assertSame('qr_generator', $row->tool);
        $this->assertSame('completed', $row->status);
        $this->assertSame($user->id, $row->user_id);
        $this->assertNull($row->original_filename);
        $this->assertNull($row->output_filename);
    }

    public function test_rapid_second_post_is_debounced(): void
    {
        $user = $this->makeUser('user');

        $this->actingAs($user)->postJson(route('qr.track'))->assertStatus(200);
        $this->actingAs($user)->postJson(route('qr.track'))->assertStatus(200);

        // Debounce (~3s window) prevents a duplicate row.
        $this->assertSame(1, ConversionHistory::count());
    }

    public function test_injected_payload_is_ignored_and_never_stored(): void
    {
        $user = $this->makeUser('user');

        $this->actingAs($user)->postJson(route('qr.track'), [
            'url'     => 'https://secret.example.com/private',
            'text'    => 'sensitive payload',
            'content' => 'do-not-store',
        ])->assertStatus(200);

        $this->assertSame(1, ConversionHistory::count());

        $row = ConversionHistory::first();
        $this->assertNull($row->original_filename);
        $this->assertNull($row->output_filename);
        $this->assertNull($row->error_message);
        // Nothing from the request body leaked into any stored column.
        $serialized = json_encode($row->toArray());
        $this->assertStringNotContainsString('secret.example.com', $serialized);
        $this->assertStringNotContainsString('sensitive payload', $serialized);
        $this->assertStringNotContainsString('do-not-store', $serialized);
    }
}
