<?php
/**
 * Smoke test for ImageToPdfService (self-contained, no external library).
 * Run: php tests/manual/smoke_fpdf.php
 */
require __DIR__ . '/../../vendor/autoload.php';

use App\Services\ImageToPdfService;

$service = new ImageToPdfService();
$temp    = sys_get_temp_dir();

// Create a test JPEG via GD
$img  = imagecreatetruecolor(200, 300);
$blue = imagecolorallocate($img, 52, 120, 246);
imagefill($img, 0, 0, $blue);
$jpgPath = $temp . '/smoke_test_portrait.jpg';
imagejpeg($img, $jpgPath, 85);
imagedestroy($img);

// Create a test PNG via GD (landscape, with transparency)
$png   = imagecreatetruecolor(300, 150);
$green = imagecolorallocate($png, 58, 170, 112);
imagefill($png, 0, 0, $green);
$pngPath = $temp . '/smoke_test_landscape.png';
imagepng($png, $pngPath);
imagedestroy($png);

echo "Smoke Test: ImageToPdfService\n";
echo str_repeat('-', 40) . "\n";

// Test 1: Single JPEG, A4
try {
    $mockJpg = new class($jpgPath) extends \Illuminate\Http\UploadedFile {
        public function __construct(private string $p) {}
        public function getClientOriginalExtension(): string { return 'jpg'; }
        public function getRealPath(): string|false { return $this->p; }
        public function getMimeType(): ?string { return 'image/jpeg'; }
        public function getSize(): int|false { return filesize($this->p); }
        public function move(string $dir, ?string $name = null): \Symfony\Component\HttpFoundation\File\File {
            $dst = $dir . DIRECTORY_SEPARATOR . $name;
            copy($this->p, $dst);
            return new \Symfony\Component\HttpFoundation\File\File($dst);
        }
    };
    $result = $service->convertToPdf([$mockJpg], 'a4');
    $size   = strlen($result['content']);
    $header = substr($result['content'], 0, 5);
    echo ($size > 500 && $header === '%PDF-')
        ? "  PASS  Single JPEG A4 → PDF ({$size} bytes)\n"
        : "  FAIL  Unexpected output: size={$size}, header=" . bin2hex($header) . "\n";
} catch (\Throwable $e) {
    echo "  FAIL  Exception: " . $e->getMessage() . "\n";
}

// Test 2: Single PNG, fit mode
try {
    $mockPng = new class($pngPath) extends \Illuminate\Http\UploadedFile {
        public function __construct(private string $p) {}
        public function getClientOriginalExtension(): string { return 'png'; }
        public function getRealPath(): string|false { return $this->p; }
        public function getMimeType(): ?string { return 'image/png'; }
        public function getSize(): int|false { return filesize($this->p); }
        public function move(string $dir, ?string $name = null): \Symfony\Component\HttpFoundation\File\File {
            $dst = $dir . DIRECTORY_SEPARATOR . $name;
            copy($this->p, $dst);
            return new \Symfony\Component\HttpFoundation\File\File($dst);
        }
    };
    $result = $service->convertToPdf([$mockPng], 'fit');
    $size   = strlen($result['content']);
    $header = substr($result['content'], 0, 5);
    echo ($size > 500 && $header === '%PDF-')
        ? "  PASS  Single PNG fit → PDF ({$size} bytes)\n"
        : "  FAIL  Unexpected output: size={$size}, header=" . bin2hex($header) . "\n";
} catch (\Throwable $e) {
    echo "  FAIL  Exception: " . $e->getMessage() . "\n";
}

@unlink($jpgPath);
@unlink($pngPath);

echo str_repeat('-', 40) . "\n";
echo "Done.\n";
