<?php

namespace App\Services;

use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Converts one or more uploaded JPG/PNG images into a single PDF document.
 *
 * Zero external dependencies.  Uses only:
 *  - PHP's getimagesize() / file_get_contents() for image introspection
 *  - PHP's built-in zlib extension (zlib_decode/zlib_encode) for PNG data
 *  - Manual PDF 1.4 binary assembly
 *
 * JPEG images are embedded as raw DCT streams (no decoding needed).
 * PNG images are parsed chunk-by-chunk; the IDAT zlib stream is re-embedded
 * using PDF's FlateDecode + PNG predictor filter, so no GD or Imagick is
 * required at runtime.  Alpha channels in RGBA/Greyscale+Alpha PNGs are
 * stripped by inflating the pixel data, removing the alpha bytes per row, and
 * re-deflating — all using PHP's native zlib functions.
 *
 * This works in every PHP context (cli, cli_server, fpm, Apache) on Windows
 * and Linux without loading any optional extension beyond zlib (which is always
 * present in XAMPP and is compiled into PHP on Debian/Bookworm).
 */
class ImageToPdfService
{
    public const MAX_IMAGES    = 20;
    public const MAX_BYTES     = 10 * 1024 * 1024;  // 10 MB per image
    public const ALLOWED_EXTS  = ['jpg', 'jpeg', 'png'];
    public const ALLOWED_MIMES = ['image/jpeg', 'image/png'];

    private const A4_W   = 210.0;   // mm
    private const A4_H   = 297.0;   // mm
    private const MARGIN = 10.0;    // mm
    private const DPI    = 96.0;

    private static function mm2pt(float $mm): float
    {
        return $mm / 25.4 * 72.0;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Public entry point
    // ─────────────────────────────────────────────────────────────────────

    /**
     * @param  UploadedFile[]  $files
     * @return array{content: string, filename: string}
     * @throws Exception
     */
    public function convertToPdf(array $files, string $pageSize = 'a4'): array
    {
        if (empty($files)) {
            throw new Exception('No images provided for conversion.');
        }
        if (\count($files) > self::MAX_IMAGES) {
            throw new Exception('Too many images. Maximum ' . self::MAX_IMAGES . ' per conversion.');
        }

        $uuid    = (string) Str::uuid();
        $workDir = storage_path('app' . DIRECTORY_SEPARATOR . 'temp_conversions' . DIRECTORY_SEPARATOR . $uuid);

        if (!is_dir($workDir) && !mkdir($workDir, 0755, true) && !is_dir($workDir)) {
            throw new Exception('Failed to create temporary working directory.');
        }

        try {
            $savedPaths = [];
            foreach ($files as $idx => $file) {
                $ext      = \strtolower($file->getClientOriginalExtension());
                $safeName = \sprintf('img_%03d_%s.%s', $idx, (string) Str::uuid(), $ext);
                $file->move($workDir, $safeName);
                $savedPaths[] = $workDir . DIRECTORY_SEPARATOR . $safeName;
            }

            $pdf = $this->buildPdf($savedPaths, $pageSize);

            return [
                'content'  => $pdf,
                'filename' => 'images_' . \date('Ymd_His') . '.pdf',
            ];
        } finally {
            $this->removeDir($workDir);
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // PDF assembly
    // ─────────────────────────────────────────────────────────────────────

    private function buildPdf(array $imagePaths, string $pageSize): string
    {
        $catalogId = 1;
        $pagesId   = 2;
        $imageIds  = [];
        $pageIds   = [];
        $imgData   = [];

        foreach ($imagePaths as $i => $path) {
            if (!\file_exists($path)) {
                throw new Exception('Image missing during assembly: ' . \basename($path));
            }

            // getimagesize() only reads the header — works without GD for JPEG/PNG
            $info = @\getimagesize($path);
            if ($info === false || $info[0] <= 0 || $info[1] <= 0) {
                throw new Exception('Could not read image dimensions — file may be corrupt.');
            }

            [$pxW, $pxH, $imgType] = $info;

            if (!\in_array($imgType, [\IMAGETYPE_JPEG, \IMAGETYPE_PNG], true)) {
                throw new Exception('Unsupported image type (only JPEG and PNG are accepted).');
            }

            if ($imgType === \IMAGETYPE_PNG) {
                $parsed     = $this->parsePng($path, $pxW, $pxH);
                $streamBytes = $parsed['stream'];
                $colorSpace  = $parsed['colorSpace'];
                $bpc         = $parsed['bpc'];
                $filter      = 'FlateDecode';
                $decodeParms = '/Predictor 15 /Colors ' . $parsed['channels']
                    . ' /BitsPerComponent ' . $bpc
                    . ' /Columns ' . $pxW;
            } else {
                $streamBytes = \file_get_contents($path);
                if ($streamBytes === false || $streamBytes === '') {
                    throw new Exception('Could not read JPEG data: ' . \basename($path));
                }
                $channels   = $info['channels'] ?? 3;
                $colorSpace = ($channels === 4) ? 'DeviceCMYK' : 'DeviceRGB';
                $bpc        = $info['bits'] ?? 8;
                $filter      = 'DCTDecode';
                $decodeParms = null;
            }

            // ── Page geometry ─────────────────────────────────────────────
            if ($pageSize === 'fit') {
                $pgWmm = $pxW / self::DPI * 25.4;
                $pgHmm = $pxH / self::DPI * 25.4;
                $imgXpt = 0.0;
                $imgYpt = 0.0;
                $imgWpt = self::mm2pt($pgWmm);
                $imgHpt = self::mm2pt($pgHmm);
            } else {
                $ar     = $pxW / $pxH;
                $pgWmm  = ($ar > 1.0) ? self::A4_H : self::A4_W;
                $pgHmm  = ($ar > 1.0) ? self::A4_W : self::A4_H;
                $printW = $pgWmm - 2.0 * self::MARGIN;
                $printH = $pgHmm - 2.0 * self::MARGIN;
                $scale  = \min($printW / $pxW, $printH / $pxH);
                $imgWmm = $pxW * $scale;
                $imgHmm = $pxH * $scale;
                $imgXmm = self::MARGIN + ($printW - $imgWmm) / 2.0;
                // PDF origin is bottom-left; top-left offset → bottom-left
                $imgYmm = $pgHmm - self::MARGIN - ($printH - $imgHmm) / 2.0 - $imgHmm;
                $imgWpt = self::mm2pt($imgWmm);
                $imgHpt = self::mm2pt($imgHmm);
                $imgXpt = self::mm2pt($imgXmm);
                $imgYpt = self::mm2pt($imgYmm);
            }

            $pgWpt = self::mm2pt($pgWmm);
            $pgHpt = self::mm2pt($pgHmm);

            $imgData[] = compact(
                'streamBytes', 'pxW', 'pxH', 'colorSpace', 'bpc',
                'filter', 'decodeParms', 'pgWpt', 'pgHpt',
                'imgXpt', 'imgYpt', 'imgWpt', 'imgHpt'
            );

            // Pre-assign non-overlapping IDs:
            // Image XObject  = 3 + i*3
            // Content stream = 3 + i*3 + 1
            // Page dict      = 3 + i*3 + 2
            $imageIds[] = 3 + $i * 3;
            $pageIds[]  = 3 + $i * 3 + 2;
        }

        // ── Build object bodies ───────────────────────────────────────────
        $objBodies = [];
        $objBodies[$catalogId] = "<</Type /Catalog /Pages {$pagesId} 0 R>>";

        $kids  = \implode(' ', \array_map(fn($id) => "{$id} 0 R", $pageIds));
        $count = \count($pageIds);
        $objBodies[$pagesId] = "<</Type /Pages /Kids [{$kids}] /Count {$count}>>";

        foreach ($imgData as $i => $img) {
            $imgId  = $imageIds[$i];
            $pageId = $pageIds[$i];
            $xName  = "Im{$i}";

            $sl  = \strlen($img['streamBytes']);
            $dp  = $img['decodeParms']
                ? " /DecodeParms <<{$img['decodeParms']}>>"
                : '';

            $objBodies[$imgId] =
                "<</Type /XObject /Subtype /Image"
                . " /Width {$img['pxW']} /Height {$img['pxH']}"
                . " /ColorSpace /{$img['colorSpace']}"
                . " /BitsPerComponent {$img['bpc']}"
                . " /Filter /{$img['filter']}{$dp}"
                . " /Length {$sl}>>\n"
                . "stream\n"
                . $img['streamBytes']
                . "\nendstream";

            $x = \round($img['imgXpt'], 4);
            $y = \round($img['imgYpt'], 4);
            $w = \round($img['imgWpt'], 4);
            $h = \round($img['imgHpt'], 4);

            $cs  = "q {$w} 0 0 {$h} {$x} {$y} cm /{$xName} Do Q";
            $csl = \strlen($cs);
            // Content stream ID is always imageId + 1 (pre-assigned: 3 + i*3 + 1)
            $cid = $imgId + 1;
            $objBodies[$cid] = "<</Length {$csl}>>\nstream\n{$cs}\nendstream";

            $pw = \round($img['pgWpt'], 4);
            $ph = \round($img['pgHpt'], 4);
            $objBodies[$pageId] =
                "<</Type /Page /Parent {$pagesId} 0 R"
                . " /MediaBox [0 0 {$pw} {$ph}]"
                . " /Resources <</XObject <</{$xName} {$imgId} 0 R>>>>"
                . " /Contents {$cid} 0 R>>";
        }

        // ── Serialise to PDF ──────────────────────────────────────────────
        \ksort($objBodies);
        $pdf   = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n";
        $xrefs = [];

        foreach ($objBodies as $id => $body) {
            $xrefs[$id] = \strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xOff  = \strlen($pdf);
        $maxId = \max(\array_keys($xrefs));
        $pdf  .= "xref\n0 " . ($maxId + 1) . "\n";
        $pdf  .= "0000000000 65535 f \n";
        for ($id = 1; $id <= $maxId; $id++) {
            $pdf .= isset($xrefs[$id])
                ? \sprintf("%010d 00000 n \n", $xrefs[$id])
                : "0000000000 65535 f \n";
        }
        $pdf .= "trailer\n<</Size " . ($maxId + 1) . " /Root {$catalogId} 0 R>>\n";
        $pdf .= "startxref\n{$xOff}\n%%EOF\n";

        return $pdf;
    }

    // ─────────────────────────────────────────────────────────────────────
    // PNG parsing  (no GD, no Imagick — pure PHP + zlib)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Parse a PNG file and return its IDAT zlib stream + colour metadata.
     *
     * For PNGs with an alpha channel (colour type 4 or 6), the alpha plane is
     * stripped from the inflated pixel data before re-deflating.
     *
     * @return array{stream: string, bpc: int, channels: int, colorSpace: string}
     */
    private function parsePng(string $path, int $pxW, int $pxH): array
    {
        $raw = \file_get_contents($path);
        if ($raw === false || \strlen($raw) < 8) {
            throw new Exception('Cannot read PNG file: ' . \basename($path));
        }
        if (\substr($raw, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            throw new Exception('Not a valid PNG file: ' . \basename($path));
        }

        $pos       = 8;
        $len       = \strlen($raw);
        $idat      = '';
        $bpc       = 8;
        $colorType = 2;   // default: RGB

        while ($pos < $len - 12) {
            $chunkLen  = \unpack('N', \substr($raw, $pos, 4))[1];
            $chunkType = \substr($raw, $pos + 4, 4);
            $chunkData = \substr($raw, $pos + 8, $chunkLen);
            $pos      += 12 + $chunkLen;

            if ($chunkType === 'IHDR') {
                $bpc       = \ord($chunkData[8]);
                $colorType = \ord($chunkData[9]);
            } elseif ($chunkType === 'IDAT') {
                $idat .= $chunkData;
            } elseif ($chunkType === 'IEND') {
                break;
            }
        }

        if ($idat === '') {
            throw new Exception('No image data found in PNG: ' . \basename($path));
        }

        // Determine colour space and channels from colour type
        switch ($colorType) {
            case 0: // Greyscale
                $channels   = 1;
                $colorSpace = 'DeviceGray';
                break;
            case 2: // RGB
                $channels   = 3;
                $colorSpace = 'DeviceRGB';
                break;
            case 3: // Indexed — treat as RGB (palette not embedded; PDF may miscolour)
                $channels   = 1;
                $colorSpace = 'DeviceGray';
                break;
            case 4: // Greyscale + Alpha
                $channels   = 1;
                $colorSpace = 'DeviceGray';
                break;
            case 6: // RGBA
                $channels   = 3;
                $colorSpace = 'DeviceRGB';
                break;
            default:
                $channels   = 3;
                $colorSpace = 'DeviceRGB';
        }

        // Strip alpha channel if present (colour types 4 and 6)
        if ($colorType === 4 || $colorType === 6) {
            $idat = $this->stripAlpha($idat, $colorType, $pxW, $pxH, $bpc);
        }

        return [
            'stream'     => $idat,
            'bpc'        => $bpc,
            'channels'   => $channels,
            'colorSpace' => $colorSpace,
        ];
    }

    /**
     * Strip the alpha channel from a zlib-compressed PNG IDAT blob.
     * Inflates → removes per-pixel alpha bytes → re-deflates.
     * Falls back silently to the original blob if zlib fails.
     */
    private function stripAlpha(string $idat, int $colorType, int $w, int $h, int $bpc): string
    {
        $inflated = @\zlib_decode($idat);
        if ($inflated === false) {
            return $idat;
        }

        $srcCh  = ($colorType === 6) ? 4 : 2;   // RGBA : GreyscaleA
        $dstCh  = ($colorType === 6) ? 3 : 1;   // RGB  : Greyscale
        $bpp    = (int) \ceil($bpc / 8);
        $srcRow = 1 + $w * $srcCh * $bpp;        // +1 = filter byte per row
        $out    = '';

        for ($r = 0; $r < $h; $r++) {
            $base = $r * $srcRow;
            if ($base >= \strlen($inflated)) {
                break;
            }
            $out .= $inflated[$base];              // filter byte
            for ($c = 0; $c < $w; $c++) {
                $p    = $base + 1 + $c * $srcCh * $bpp;
                $out .= \substr($inflated, $p, $dstCh * $bpp);  // skip alpha
            }
        }

        $recomp = @\zlib_encode($out, \ZLIB_ENCODING_DEFLATE);
        return ($recomp !== false) ? $recomp : $idat;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────

    private function removeDir(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $items = @\scandir($dir);
        if (!$items) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            \is_dir($path) ? $this->removeDir($path) : @\unlink($path);
        }
        @\rmdir($dir);
    }
}
