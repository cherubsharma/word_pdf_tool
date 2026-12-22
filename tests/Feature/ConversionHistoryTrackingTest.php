<?php

namespace Tests\Feature;

use App\Models\ConversionHistory;
use App\Models\User;
use App\Services\DocumentConverterService;
use App\Services\ImageToPdfService;
use App\Services\PdfToWordConverterService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BuildsPdfFixtures;
use Tests\TestCase;

class ConversionHistoryTrackingTest extends TestCase
{
    use RefreshDatabase;
    use BuildsPdfFixtures;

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

    // ── Word → PDF ───────────────────────────────────────────────────────

    public function test_word_to_pdf_success_creates_one_completed_row_for_auth_user(): void
    {
        $user = $this->makeUser('user');

        $mock = Mockery::mock(DocumentConverterService::class);
        $mock->shouldReceive('isAvailable')->once()->andReturn(true);
        $mock->shouldReceive('convertToPdf')->once()->andReturn([
            'content'       => '%PDF-1.4 fake',
            'original_name' => 'report.docx',
            'pdf_name'      => 'report.pdf',
        ]);
        $this->app->instance(DocumentConverterService::class, $mock);

        $file = UploadedFile::fake()->create('report.docx', 200, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

        $response = $this->actingAs($user)->post('/convert', ['file' => $file]);

        $response->assertStatus(200);
        $this->assertSame(1, ConversionHistory::count());

        $row = ConversionHistory::first();
        $this->assertSame('word_to_pdf', $row->tool);
        $this->assertSame('completed', $row->status);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame('report.docx', $row->original_filename);
        $this->assertSame('report.pdf', $row->output_filename);
        $this->assertSame(strlen('%PDF-1.4 fake'), $row->output_size);
        $this->assertNotNull($row->duration_ms);
    }

    public function test_word_to_pdf_503_records_failed_row_with_sanitized_message(): void
    {
        $user = $this->makeUser('user');

        $mock = Mockery::mock(DocumentConverterService::class);
        $mock->shouldReceive('isAvailable')->once()->andReturn(false);
        $mock->shouldReceive('getInstallationInstructions')->once()->andReturn(['Install LibreOffice']);
        $this->app->instance(DocumentConverterService::class, $mock);

        $file = UploadedFile::fake()->create('report.docx', 200, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

        $response = $this->actingAs($user)->post('/convert', ['file' => $file]);

        $response->assertStatus(503);
        $this->assertSame(1, ConversionHistory::count());

        $row = ConversionHistory::first();
        $this->assertSame('failed', $row->status);
        $this->assertSame('LibreOffice is not available.', $row->error_message);
        // No stuck "processing" row.
        $this->assertSame(0, ConversionHistory::where('status', 'processing')->count());
        // No filesystem path leaked.
        $this->assertStringNotContainsString('/', (string) $row->error_message);
        $this->assertStringNotContainsString('\\', (string) $row->error_message);
    }

    public function test_word_to_pdf_throwable_records_failed_row_and_returns_500(): void
    {
        $user = $this->makeUser('user');

        $mock = Mockery::mock(DocumentConverterService::class);
        $mock->shouldReceive('isAvailable')->once()->andReturn(true);
        $mock->shouldReceive('convertToPdf')->once()->andThrow(new \RuntimeException('C:\\tmp\\secret\\boom'));
        $this->app->instance(DocumentConverterService::class, $mock);

        $file = UploadedFile::fake()->create('report.docx', 200, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

        $response = $this->actingAs($user)->post('/convert', ['file' => $file]);

        $response->assertStatus(500);
        $this->assertSame(1, ConversionHistory::count());

        $row = ConversionHistory::first();
        $this->assertSame('failed', $row->status);
        $this->assertSame('Conversion failed.', $row->error_message);
        // The raw exception path/message is never persisted.
        $this->assertStringNotContainsString('secret', (string) $row->error_message);
        $this->assertSame(0, ConversionHistory::where('status', 'processing')->count());
    }

    public function test_guest_word_to_pdf_success_creates_no_row(): void
    {
        $mock = Mockery::mock(DocumentConverterService::class);
        $mock->shouldReceive('isAvailable')->once()->andReturn(true);
        $mock->shouldReceive('convertToPdf')->once()->andReturn([
            'content'       => $this->makePdf(1),
            'original_name' => 'report.docx',
            'pdf_name'      => 'report.pdf',
        ]);
        $this->app->instance(DocumentConverterService::class, $mock);

        $file = UploadedFile::fake()->create('report.docx', 200, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

        $response = $this->post('/convert', ['file' => $file]);

        $response->assertStatus(200);
        $this->assertSame(0, ConversionHistory::count());
    }

    public function test_word_to_pdf_validation_failure_creates_no_row(): void
    {
        $user = $this->makeUser('user');

        $response = $this->actingAs($user)->postJson('/convert', []);

        $response->assertStatus(422);
        $this->assertSame(0, ConversionHistory::count());
    }

    public function test_status_endpoint_creates_no_history_row(): void
    {
        $user = $this->makeUser('user');

        $this->actingAs($user)->getJson('/convert/status')->assertStatus(200);

        $this->assertSame(0, ConversionHistory::count());
    }

    public function test_tracking_failure_does_not_break_conversion_response(): void
    {
        $user = $this->makeUser('user');

        $mock = Mockery::mock(DocumentConverterService::class);
        $mock->shouldReceive('isAvailable')->once()->andReturn(true);
        $mock->shouldReceive('convertToPdf')->once()->andReturn([
            'content'       => '%PDF-1.4 fake',
            'original_name' => 'report.docx',
            'pdf_name'      => 'report.pdf',
        ]);
        $this->app->instance(DocumentConverterService::class, $mock);

        // Simulate the tracking layer being unhealthy: drop the table so any DB
        // write throws. The real ConversionHistoryService swallows those errors
        // (report + continue), so the conversion must still return the normal
        // 200 binary with the correct body.
        \Illuminate\Support\Facades\Schema::drop('conversion_histories');

        $file = UploadedFile::fake()->create('report.docx', 200, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

        $response = $this->actingAs($user)->post('/convert', ['file' => $file]);

        $response->assertStatus(200);
        $this->assertEquals('%PDF-1.4 fake', $response->getContent());
    }

    // ── PDF → Word ─────────────────────────────────────────────────────────

    public function test_pdf_to_word_success_creates_completed_row(): void
    {
        $user = $this->makeUser('user');

        $mock = Mockery::mock(PdfToWordConverterService::class);
        $mock->shouldReceive('isAvailable')->once()->andReturn(true);
        $mock->shouldReceive('convertToDocx')->once()->andReturn([
            'content'       => 'DOCX-BYTES',
            'original_name' => 'paper.pdf',
            'docx_name'     => 'paper.docx',
        ]);
        $this->app->instance(PdfToWordConverterService::class, $mock);

        $file = UploadedFile::fake()->create('paper.pdf', 300, 'application/pdf');

        $response = $this->actingAs($user)->post('/pdf-to-word', ['file' => $file]);

        $response->assertStatus(200);
        $this->assertSame(1, ConversionHistory::count());

        $row = ConversionHistory::first();
        $this->assertSame('pdf_to_word', $row->tool);
        $this->assertSame('completed', $row->status);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame('paper.docx', $row->output_filename);
        $this->assertSame(strlen('DOCX-BYTES'), $row->output_size);
    }

    // ── Image → PDF ──────────────────────────────────────────────────────

    public function test_image_to_pdf_success_creates_row_with_image_count(): void
    {
        $user = $this->makeUser('user');

        $mock = Mockery::mock(ImageToPdfService::class);
        $mock->shouldReceive('convertToPdf')->once()->andReturn([
            'content'  => '%PDF-1.4 images',
            'filename' => 'images.pdf',
        ]);
        $this->app->instance(ImageToPdfService::class, $mock);

        $images = [
            UploadedFile::fake()->image('a.jpg', 50, 50),
            UploadedFile::fake()->image('b.png', 50, 50),
        ];

        $response = $this->actingAs($user)->post('/image-to-pdf', [
            'images'    => $images,
            'page_size' => 'a4',
        ]);

        $response->assertStatus(200);
        $this->assertSame(1, ConversionHistory::count());

        $row = ConversionHistory::first();
        $this->assertSame('image_to_pdf', $row->tool);
        $this->assertSame('completed', $row->status);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame(2, $row->image_count);
        $this->assertNotNull($row->file_size);
        $this->assertSame(strlen('%PDF-1.4 images'), $row->output_size);
    }

    // ── One row per call ───────────────────────────────────────────────────

    public function test_repeated_calls_create_distinct_rows_one_per_call(): void
    {
        $user = $this->makeUser('user');

        $mock = Mockery::mock(DocumentConverterService::class);
        $mock->shouldReceive('isAvailable')->andReturn(true);
        $mock->shouldReceive('convertToPdf')->andReturn([
            'content'       => '%PDF-1.4 fake',
            'original_name' => 'report.docx',
            'pdf_name'      => 'report.pdf',
        ]);
        $this->app->instance(DocumentConverterService::class, $mock);

        for ($i = 0; $i < 3; $i++) {
            $file = UploadedFile::fake()->create('report.docx', 200, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
            $this->actingAs($user)->post('/convert', ['file' => $file])->assertStatus(200);
        }

        $this->assertSame(3, ConversionHistory::count());
    }
}
