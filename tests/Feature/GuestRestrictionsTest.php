<?php

namespace Tests\Feature;

use App\Models\ConversionHistory;
use App\Models\User;
use App\Services\DocumentConverterService;
use App\Services\GuestPageLimitService;
use App\Services\ImageToPdfService;
use App\Services\PdfPageCounter;
use App\Services\PdfToWordConverterService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BuildsPdfFixtures;
use Tests\TestCase;

class GuestRestrictionsTest extends TestCase
{
    use RefreshDatabase;
    use BuildsPdfFixtures;

    private const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function tempListing(): array
    {
        $dir = storage_path('app/temp_conversions');

        return is_dir($dir) ? array_values(array_diff(scandir($dir), ['.', '..'])) : [];
    }

    private function fakeWord(string $pdfBytes, bool $expectCall = true): void
    {
        $m = Mockery::mock(DocumentConverterService::class);
        $m->shouldReceive('isAvailable')->andReturn(true);
        $expectation = $m->shouldReceive('convertToPdf');
        $expectCall ? $expectation->andReturn([
            'content' => $pdfBytes, 'original_name' => 'r.docx', 'pdf_name' => 'r.pdf',
        ]) : $expectation->never();
        $this->app->instance(DocumentConverterService::class, $m);
    }

    private function fakePdfToWord(bool $expectCall): void
    {
        $m = Mockery::mock(PdfToWordConverterService::class);
        $m->shouldReceive('isAvailable')->andReturn(true);
        if ($expectCall) {
            $m->shouldReceive('convertToDocx')->andReturn([
                'content' => 'DOCX', 'original_name' => 'p.pdf', 'docx_name' => 'p.docx',
            ]);
        } else {
            $m->shouldReceive('convertToDocx')->never();
        }
        $this->app->instance(PdfToWordConverterService::class, $m);
    }

    private function docx(): UploadedFile
    {
        return UploadedFile::fake()->create('r.docx', 50, self::DOCX);
    }

    private function pdfUpload(string $bytes, string $name = 'p.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    /** @var string[] real PNG files written by images(); removed in tearDown */
    private array $imagePaths = [];

    /**
     * Real PNG uploads backed by plain files. UploadedFile::fake() keeps a
     * tmpfile() handle open, which on Windows stops ImageToPdfService from
     * deleting the moved file and therefore from removing its work dir.
     */
    private function images(int $n): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $path = tempnam(sys_get_temp_dir(), 'grt');
            $img  = imagecreatetruecolor(20, 20);
            imagepng($img, $path);
            imagedestroy($img);
            $this->imagePaths[] = $path;
            $out[] = new UploadedFile($path, "i{$i}.png", 'image/png', null, true);
        }

        return $out;
    }

    protected function tearDown(): void
    {
        foreach ($this->imagePaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->imagePaths = [];

        parent::tearDown();
    }

    private function assertRejected($response, string $message = GuestPageLimitService::MESSAGE): void
    {
        $response->assertStatus(422)
            ->assertJson([
                'success'        => false,
                'message'        => $message,
                'login_required' => true,
                'login_url'      => route('login'),
            ]);
        $body = $response->getContent();
        $this->assertStringNotContainsString('%PDF', $body);
        $this->assertStringNotContainsString('storage', $body);
        $this->assertStringNotContainsString('temp_conversions', $body);
        $this->assertStringNotContainsString('Exception', $body);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    // ── PdfPageCounter ───────────────────────────────────────────────────

    public function test_counter_counts_classic_pdfs(): void
    {
        $c = new PdfPageCounter();
        $this->assertSame(1, $c->count($this->makePdf(1)));
        $this->assertSame(10, $c->count($this->makePdf(10)));
        $this->assertSame(11, $c->count($this->makePdf(11)));
    }

    public function test_counter_reads_object_streams_and_xref_stream(): void
    {
        $this->assertSame(12, (new PdfPageCounter())->count($this->makeObjStmPdf(12)));
    }

    public function test_counter_honours_incremental_update_latest_wins(): void
    {
        $this->assertSame(12, (new PdfPageCounter())->count($this->makeIncrementalPdf(2, 12)));
    }

    public function test_counter_walks_nested_page_trees(): void
    {
        $this->assertSame(11, (new PdfPageCounter())->count($this->makeNestedPdf(11)));
    }

    public function test_counter_is_conservative_with_lying_count(): void
    {
        $c = new PdfPageCounter();
        $this->assertSame(12, $c->count($this->makeLiarPdf(12, 3)));
        $this->assertSame(50, $c->count($this->makeLiarPdf(2, 50)));
    }

    public function test_counter_returns_null_for_unreadable_input(): void
    {
        $c = new PdfPageCounter();
        $this->assertNull($c->count(''));
        $this->assertNull($c->count('not a pdf at all'));
        $this->assertNull($c->count("%PDF-1.4\nrandom \x00\x01 garbage"));
        $this->assertNull($c->count(substr($this->makePdf(3), 0, 60)));
        $this->assertNull($c->count($this->makeEncryptedPdf(3)));
        $this->assertNull($c->count(random_bytes(2048)));
    }

    public function test_counter_matches_real_image_to_pdf_output(): void
    {
        $before = $this->tempListing();
        $result = app(ImageToPdfService::class)->convertToPdf($this->images(3), 'a4');
        $this->assertSame(3, (new PdfPageCounter())->count($result['content']));
        $this->assertSame($before, $this->tempListing());
    }

    // ── Guest: Word → PDF ────────────────────────────────────────────────

    public function test_guest_word_with_10_pages_is_allowed(): void
    {
        $this->fakeWord($this->makePdf(10));

        $this->post('/convert', ['file' => $this->docx()])
            ->assertStatus(200)
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_guest_word_with_11_pages_is_rejected_without_history_or_temp_changes(): void
    {
        $this->fakeWord($this->makePdf(11));
        $before = $this->tempListing();

        $response = $this->postJson('/convert', ['file' => $this->docx()]);

        $this->assertRejected($response);
        $response->assertJsonPath('errors.file.0', GuestPageLimitService::MESSAGE);
        $this->assertSame(0, ConversionHistory::count());
        $this->assertSame($before, $this->tempListing());
    }

    public function test_guest_word_unverifiable_output_is_rejected_safely(): void
    {
        $this->fakeWord('%PDF-1.4 garbage');

        $this->assertRejected(
            $this->postJson('/convert', ['file' => $this->docx()]),
            GuestPageLimitService::UNVERIFIED_MESSAGE
        );
    }

    public function test_client_supplied_page_counts_are_ignored_for_word(): void
    {
        $this->fakeWord($this->makePdf(11));

        $this->assertRejected($this->postJson('/convert', [
            'file' => $this->docx(), 'pages' => 1, 'page_count' => 1, 'total_pages' => 1,
        ]));
    }

    public function test_guest_can_convert_three_times_within_limit(): void
    {
        $this->fakeWord($this->makePdf(10));

        for ($i = 0; $i < 3; $i++) {
            $this->post('/convert', ['file' => $this->docx()])->assertStatus(200);
        }
    }

    public function test_guest_word_invalid_uploads_keep_existing_errors(): void
    {
        $this->fakeWord($this->makePdf(1), false);

        $this->postJson('/convert', [])->assertStatus(422)->assertJsonValidationErrors(['file']);
        $this->postJson('/convert', ['file' => UploadedFile::fake()->create('a.txt', 1, 'text/plain')])
            ->assertStatus(422)
            ->assertJsonMissing(['login_required' => true]);
    }

    // ── Guest: PDF → Word ────────────────────────────────────────────────

    public function test_guest_pdf_with_10_pages_is_allowed(): void
    {
        $this->fakePdfToWord(true);

        $this->post('/pdf-to-word', ['file' => $this->pdfUpload($this->makePdf(10))])->assertStatus(200);
    }

    public function test_guest_pdf_with_11_pages_is_rejected_and_converter_not_called(): void
    {
        $this->fakePdfToWord(false);
        $before = $this->tempListing();

        $response = $this->postJson('/pdf-to-word', ['file' => $this->pdfUpload($this->makePdf(11))]);

        $this->assertRejected($response);
        $this->assertSame(0, ConversionHistory::count());
        $this->assertSame($before, $this->tempListing());
    }

    public function test_guest_corrupt_and_encrypted_pdfs_get_safe_422(): void
    {
        $this->fakePdfToWord(false);

        foreach (["%PDF-1.4\ngarbage only", $this->makeEncryptedPdf(2), substr($this->makePdf(5), 0, 80)] as $bytes) {
            $this->assertRejected(
                $this->postJson('/pdf-to-word', ['file' => $this->pdfUpload($bytes)]),
                GuestPageLimitService::UNVERIFIED_MESSAGE
            );
        }
    }

    public function test_client_supplied_page_counts_are_ignored_for_pdf(): void
    {
        $this->fakePdfToWord(false);

        $this->assertRejected($this->postJson('/pdf-to-word', [
            'file' => $this->pdfUpload($this->makePdf(11)), 'pages' => 1, 'page_count' => 1,
        ]));
    }

    public function test_guest_pdf_rejects_object_stream_pdf_over_limit(): void
    {
        $this->fakePdfToWord(false);

        $this->assertRejected($this->postJson('/pdf-to-word', ['file' => $this->pdfUpload($this->makeObjStmPdf(11))]));
    }

    public function test_guest_pdf_invalid_upload_keeps_existing_errors(): void
    {
        $this->fakePdfToWord(false);

        $this->postJson('/pdf-to-word', [])->assertStatus(422)->assertJsonValidationErrors(['file']);
        $this->postJson('/pdf-to-word', ['file' => UploadedFile::fake()->create('x.docx', 1, self::DOCX)])
            ->assertStatus(422)
            ->assertJsonMissing(['login_required' => true]);
    }

    // ── Guest: Image → PDF ───────────────────────────────────────────────

    public function test_guest_image_request_with_10_images_is_allowed_and_yields_10_pages(): void
    {
        $before = $this->tempListing();

        $response = $this->post('/image-to-pdf', ['images' => $this->images(10)]);

        $response->assertStatus(200);
        $this->assertSame(10, (new PdfPageCounter())->count($response->getContent()));
        $this->assertSame($before, $this->tempListing());
    }

    public function test_guest_image_request_with_11_images_is_rejected(): void
    {
        $before = $this->tempListing();

        $response = $this->postJson('/image-to-pdf', ['images' => $this->images(11)]);

        $this->assertRejected($response);
        $response->assertJsonPath('errors.images.0', GuestPageLimitService::MESSAGE);
        $this->assertSame(0, ConversionHistory::count());
        $this->assertSame($before, $this->tempListing());
    }

    public function test_client_supplied_page_counts_are_ignored_for_images(): void
    {
        $this->assertRejected($this->postJson('/image-to-pdf', [
            'images' => $this->images(11), 'pages' => 1, 'page_count' => 1,
        ]));
    }

    public function test_guest_image_invalid_files_keep_existing_errors(): void
    {
        $this->postJson('/image-to-pdf', [])->assertStatus(422);
        $this->postJson('/image-to-pdf', ['images' => [UploadedFile::fake()->image('a.gif', 10, 10)]])
            ->assertStatus(422)
            ->assertJsonMissing(['login_required' => true]);
    }

    // ── Authenticated: unrestricted ──────────────────────────────────────

    /** @return array<string,array{string}> */
    public static function roles(): array
    {
        return ['user' => ['user'], 'owner' => ['owner']];
    }

    #[DataProvider('roles')]
    public function test_authenticated_word_is_not_limited_and_creates_history(string $role): void
    {
        $this->fakeWord($this->makePdf(11));
        $user = $this->userWithRole($role);

        $this->actingAs($user)->post('/convert', ['file' => $this->docx()])->assertStatus(200);

        $this->assertSame(1, ConversionHistory::where('user_id', $user->id)->where('tool', 'word_to_pdf')->where('status', 'completed')->count());
    }

    #[DataProvider('roles')]
    public function test_authenticated_pdf_to_word_is_not_limited_and_creates_history(string $role): void
    {
        $this->fakePdfToWord(true);
        $user = $this->userWithRole($role);

        $this->actingAs($user)->post('/pdf-to-word', ['file' => $this->pdfUpload($this->makePdf(11))])->assertStatus(200);

        $this->assertSame(1, ConversionHistory::where('user_id', $user->id)->where('tool', 'pdf_to_word')->where('status', 'completed')->count());
    }

    #[DataProvider('roles')]
    public function test_authenticated_pdf_to_word_skips_page_inspection_even_for_unparsable_pdf(string $role): void
    {
        $this->fakePdfToWord(true);

        $this->actingAs($this->userWithRole($role))
            ->post('/pdf-to-word', ['file' => $this->pdfUpload("%PDF-1.4\nnot parsable")])
            ->assertStatus(200);
    }

    #[DataProvider('roles')]
    public function test_authenticated_image_to_pdf_is_not_limited_and_creates_history(string $role): void
    {
        $user = $this->userWithRole($role);

        $before = $this->tempListing();

        $response = $this->actingAs($user)->post('/image-to-pdf', ['images' => $this->images(12)]);

        $response->assertStatus(200);
        $this->assertSame($before, $this->tempListing());
        $this->assertSame(12, (new PdfPageCounter())->count($response->getContent()));
        $this->assertSame(1, ConversionHistory::where('user_id', $user->id)->where('tool', 'image_to_pdf')->where('status', 'completed')->count());
    }

    // ── CSRF (structural; Laravel skips CSRF while unit testing) ─────────

    public function test_converter_routes_remain_in_the_web_group_with_csrf(): void
    {
        foreach (['document.convert', 'pdf.to.word.convert', 'image.to.pdf.convert'] as $name) {
            $route = app('router')->getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains('web', $route->gatherMiddleware(), $name);
        }

        $bootstrap = file_get_contents(base_path('bootstrap/app.php'));
        $this->assertStringNotContainsString('validateCsrfTokens', $bootstrap);
    }

    // ── QR Code Generator: login only ────────────────────────────────────

    public function test_guest_qr_generator_entry_redirects_to_login_with_status_and_intended_url(): void
    {
        $response = $this->get('/qr-generator');

        $response->assertRedirect(route('login'));
        $response->assertSessionHas('status', 'Please log in to access the QR Code Generator.');
        $this->assertStringEndsWith('/qr-generator', (string) session('url.intended'));
    }

    #[DataProvider('roles')]
    public function test_authenticated_qr_generator_entry_redirects_to_tab(string $role): void
    {
        $this->actingAs($this->userWithRole($role))
            ->get('/qr-generator')
            ->assertRedirect(url('/') . '#qr-generator');
    }

    public function test_guest_qr_track_is_rejected_without_history_row(): void
    {
        $this->postJson(route('qr.track'))->assertStatus(401);
        $this->post(route('qr.track'))->assertRedirect(route('login'));
        $this->assertSame(0, ConversionHistory::count());
    }

    #[DataProvider('roles')]
    public function test_authenticated_qr_track_creates_completed_row(string $role): void
    {
        $user = $this->userWithRole($role);

        $this->actingAs($user)->postJson(route('qr.track'))->assertStatus(200);

        $this->assertSame(1, ConversionHistory::where('user_id', $user->id)
            ->where('tool', 'qr_generator')->where('status', 'completed')->count());
    }

    public function test_guest_homepage_locks_qr_tab_and_omits_generator_form(): void
    {
        $html = $this->get('/')->assertStatus(200)->getContent();

        $this->assertStringContainsString('data-is-guest="1"', $html);
        $this->assertStringContainsString('data-login-url="' . route('login') . '"', $html);
        $this->assertStringContainsString('data-qr-entry-url="' . url('/qr-generator') . '"', $html);
        $this->assertStringContainsString('id="tab-qr-generator"', $html);
        $this->assertStringContainsString('data-requires-login="1"', $html);
        $this->assertStringContainsString('tool-tab--locked', $html);
        $this->assertStringContainsString('Log in to use the QR Code Generator', $html);
        $this->assertStringContainsString('Please log in to use the QR Code Generator.', $html);
        $this->assertStringNotContainsString('id="qr-text"', $html);
        $this->assertStringNotContainsString('id="qr-generate-button"', $html);
    }

    #[DataProvider('roles')]
    public function test_authenticated_homepage_keeps_full_qr_generator(string $role): void
    {
        $html = $this->actingAs($this->userWithRole($role))->get('/')->assertStatus(200)->getContent();

        $this->assertStringContainsString('data-is-guest="0"', $html);
        $this->assertStringContainsString('id="tab-qr-generator"', $html);
        $this->assertStringContainsString('id="qr-text"', $html);
        $this->assertStringContainsString('id="qr-generate-button"', $html);
        $this->assertStringNotContainsString('data-requires-login', $html);
        $this->assertStringNotContainsString('tool-tab--locked', $html);
    }

    public function test_frontend_script_handles_guest_qr_and_login_required(): void
    {
        $js = file_get_contents(public_path('js/app.js'));

        $this->assertStringContainsString("wanted === 'qr-generator' && isGuest", $js);
        $this->assertStringContainsString('Please log in to use the QR Code Generator.', $js);
        $this->assertStringContainsString('login_required', $js);
        $this->assertSame(3, substr_count($js, 'showLoginRequired(errorData);'));
        $this->assertStringContainsString("'qr-generator'];", $js);
        $this->assertMatchesRegularExpression("/TAB_HASH_ALLOWLIST = \[[^\]]*'qr-generator'/", $js);
    }
}
