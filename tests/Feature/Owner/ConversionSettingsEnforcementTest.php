<?php

namespace Tests\Feature\Owner;

use App\Models\User;
use App\Services\DocumentConverterService;
use App\Services\ImageToPdfService;
use App\Services\PdfToWordConverterService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class ConversionSettingsEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget(SettingsService::CACHE_KEY);
        // These tests exercise owner-configured limits, not the guest page policy.
        $this->actingAs(User::factory()->create());
    }

    private function fakeWord(): void
    {
        $m = Mockery::mock(DocumentConverterService::class);
        $m->shouldReceive('isAvailable')->andReturn(true);
        $m->shouldReceive('convertToPdf')->andReturn([
            'content' => '%PDF-1.4 fake', 'original_name' => 'r.docx', 'pdf_name' => 'r.pdf',
        ]);
        $this->app->instance(DocumentConverterService::class, $m);
    }

    public function test_word_limit_is_enforced(): void
    {
        $this->fakeWord();
        app(SettingsService::class)->set('word_to_pdf_max_kb', 100);

        $this->postJson('/convert', ['file' => UploadedFile::fake()->create('big.docx', 200, self::DOCX)])
            ->assertStatus(422);
        $this->postJson('/convert', ['file' => UploadedFile::fake()->create('ok.docx', 50, self::DOCX)])
            ->assertStatus(200);
    }

    public function test_word_defaults_unchanged_and_extensions_still_enforced(): void
    {
        $this->fakeWord();
        $this->postJson('/convert', ['file' => UploadedFile::fake()->create('a.docx', 20000, self::DOCX)])
            ->assertStatus(200);
        $this->postJson('/convert', ['file' => UploadedFile::fake()->create('a.docx', 26000, self::DOCX)])
            ->assertStatus(422);

        app(SettingsService::class)->set('word_to_pdf_max_kb', 51200);
        $this->postJson('/convert', ['file' => UploadedFile::fake()->create('a.txt', 1, 'text/plain')])
            ->assertStatus(422);
        $this->postJson('/convert', ['file' => UploadedFile::fake()->create('a.exe', 1, 'application/octet-stream')])
            ->assertStatus(422);
    }

    public function test_pdf_to_word_limit_is_enforced(): void
    {
        $m = Mockery::mock(PdfToWordConverterService::class);
        $m->shouldReceive('isAvailable')->andReturn(true);
        $m->shouldReceive('convertToDocx')->andReturn([
            'content' => 'DOCX', 'original_name' => 'p.pdf', 'docx_name' => 'p.docx',
        ]);
        $this->app->instance(PdfToWordConverterService::class, $m);

        app(SettingsService::class)->set('pdf_to_word_max_kb', 100);

        $this->postJson('/pdf-to-word', ['file' => UploadedFile::fake()->create('big.pdf', 200, 'application/pdf')])
            ->assertStatus(422);
        $this->postJson('/pdf-to-word', ['file' => UploadedFile::fake()->create('ok.pdf', 50, 'application/pdf')])
            ->assertStatus(200);

        app(SettingsService::class)->set('pdf_to_word_max_kb', 51200);
        $this->postJson('/pdf-to-word', ['file' => UploadedFile::fake()->create('x.docx', 1, self::DOCX)])
            ->assertStatus(422);
    }

    private function fakeImages(): void
    {
        $m = Mockery::mock(ImageToPdfService::class);
        $m->shouldReceive('convertToPdf')->andReturn(['content' => '%PDF-1.4 i', 'filename' => 'images.pdf']);
        $this->app->instance(ImageToPdfService::class, $m);
    }

    private function images(int $n): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = UploadedFile::fake()->image("i{$i}.jpg", 20, 20);
        }

        return $out;
    }

    public function test_image_count_setting_is_enforced(): void
    {
        $this->fakeImages();
        app(SettingsService::class)->set('image_to_pdf_max_count', 1);

        $this->postJson('/image-to-pdf', ['images' => $this->images(2)])->assertStatus(422);
        $this->postJson('/image-to-pdf', ['images' => $this->images(1)])->assertStatus(200);
    }

    public function test_image_size_setting_is_enforced(): void
    {
        $this->fakeImages();
        app(SettingsService::class)->set('image_to_pdf_max_kb', 1);

        $this->postJson('/image-to-pdf', [
            'images' => [UploadedFile::fake()->image('big.jpg', 600, 600)->size(5)],
        ])->assertStatus(422);
    }

    public function test_image_defaults_unchanged_and_bad_extension_rejected(): void
    {
        $this->fakeImages();
        $this->postJson('/image-to-pdf', ['images' => $this->images(20)])->assertStatus(200);
        $this->postJson('/image-to-pdf', ['images' => $this->images(21)])->assertStatus(422);

        app(SettingsService::class)->set('image_to_pdf_max_kb', 51200);
        $this->postJson('/image-to-pdf', ['images' => [UploadedFile::fake()->image('a.gif', 10, 10)]])
            ->assertStatus(422);
    }
}
