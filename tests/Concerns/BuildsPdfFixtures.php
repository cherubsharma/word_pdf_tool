<?php

namespace Tests\Concerns;

/**
 * Hand-built PDF fixtures for page-count tests (no external tools).
 */
trait BuildsPdfFixtures
{
    /**
     * Assemble objects (num => body) into a classic-xref PDF.
     *
     * @param array<int,string> $objects
     */
    protected function assemblePdf(array $objects, int $root = 1, string $trailerExtra = '', string $header = "%PDF-1.4\n"): string
    {
        $out     = $header;
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($out);
            $out .= "{$num} 0 obj\n{$body}\nendobj\n";
        }
        $max      = max(array_keys($objects));
        $xrefPos  = strlen($out);
        $out     .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) {
            $out .= isset($offsets[$i])
                ? sprintf("%010d 00000 n \n", $offsets[$i])
                : "0000000000 65535 f \n";
        }
        $out .= "trailer\n<< /Size " . ($max + 1) . " /Root {$root} 0 R {$trailerExtra} >>\nstartxref\n{$xrefPos}\n%%EOF\n";

        return $out;
    }

    /** One-page PDF ($w x $h pt) with an uncompressed content stream and Helvetica as /F1. */
    protected function makeTextPdf(float $w, float $h, string $content): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$w} {$h}] /Contents 4 0 R"
                . ' /Resources << /Font << /F1 << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> >> >> >>',
            4 => '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream",
        ];

        return $this->assemblePdf($objects);
    }

    /** Classic flat PDF with $pages pages. */
    protected function makePdf(int $pages): string
    {
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        $kids    = [];
        for ($i = 0; $i < $pages; $i++) {
            $n        = 3 + $i;
            $kids[]   = "{$n} 0 R";
            $objects[$n] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>';
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . "] /Count {$pages} >>";
        ksort($objects);

        return $this->assemblePdf($objects);
    }

    /** Page tree inside a Flate object stream, with an XRef-stream trailer. */
    protected function makeObjStmPdf(int $pages): string
    {
        $bodies = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        $kids   = [];
        for ($i = 0; $i < $pages; $i++) {
            $n          = 3 + $i;
            $kids[]     = "{$n} 0 R";
            $bodies[$n] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>';
        }
        $bodies[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . "] /Count {$pages} >>";
        ksort($bodies);

        $header = '';
        $data   = '';
        foreach ($bodies as $num => $body) {
            $header .= $num . ' ' . strlen($data) . ' ';
            $data   .= $body . "\n";
        }
        $stream   = gzcompress($header . $data);
        $streamNo = $pages + 3;
        $xrefNo   = $pages + 4;
        $out      = "%PDF-1.5\n";
        $objPos   = strlen($out);
        $out     .= "{$streamNo} 0 obj\n<< /Type /ObjStm /N " . count($bodies) . ' /First ' . strlen($header)
            . ' /Filter /FlateDecode /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream\nendobj\n";
        $xrefPos  = strlen($out);
        $xdata    = gzcompress(str_repeat("\x00\x00\x00\x00", 1));
        $out     .= "{$xrefNo} 0 obj\n<< /Type /XRef /Size " . ($xrefNo + 1) . ' /W [1 2 1] /Root 1 0 R /Filter /FlateDecode /Length '
            . strlen($xdata) . " >>\nstream\n" . $xdata . "\nendstream\nendobj\n";
        $out     .= "startxref\n{$xrefPos}\n%%EOF\n";
        unset($objPos);

        return $out;
    }

    /** Base PDF with $first pages, then an incremental update replacing the page tree with $second pages. */
    protected function makeIncrementalPdf(int $first, int $second): string
    {
        $base = $this->makePdf($first);
        $out  = $base;

        $kids = [];
        $new  = '';
        $start = 3 + $first;
        for ($i = 0; $i < $second; $i++) {
            $n      = $start + $i;
            $kids[] = "{$n} 0 R";
            $new   .= "{$n} 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>\nendobj\n";
        }
        $new .= "2 0 obj\n<< /Type /Pages /Kids [" . implode(' ', $kids) . "] /Count {$second} >>\nendobj\n";
        $prev = strlen($base);
        $out .= $new;
        $out .= "xref\n0 1\n0000000000 65535 f \ntrailer\n<< /Size " . ($start + $second) . " /Root 1 0 R /Prev 0 >>\nstartxref\n{$prev}\n%%EOF\n";

        return $out;
    }

    /** Pages tree with intermediate nodes (groups of up to 4 leaves). */
    protected function makeNestedPdf(int $pages): string
    {
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        $groups  = array_chunk(range(1, $pages), 4);
        $next    = 3;
        $top     = [];
        foreach ($groups as $group) {
            $groupNo = $next++;
            $top[]   = "{$groupNo} 0 R";
            $leafRefs = [];
            foreach ($group as $_) {
                $leafNo            = $next++;
                $leafRefs[]        = "{$leafNo} 0 R";
                $objects[$leafNo]  = "<< /Type /Page /Parent {$groupNo} 0 R >>";
            }
            $objects[$groupNo] = "<< /Type /Pages /Parent 2 0 R /Kids [" . implode(' ', $leafRefs) . '] /Count ' . count($group) . ' >>';
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $top) . "] /Count {$pages} >>";
        ksort($objects);

        return $this->assemblePdf($objects);
    }

    /** PDF whose root /Count differs from the real number of leaves. */
    protected function makeLiarPdf(int $actual, int $claimed): string
    {
        return preg_replace('/\/Count \d+ >>/', "/Count {$claimed} >>", $this->makePdf($actual), 1);
    }

    /** Classic PDF whose trailer carries /Encrypt. */
    protected function makeEncryptedPdf(int $pages = 1): string
    {
        $pdf = $this->makePdf($pages);

        return str_replace('/Root 1 0 R', '/Root 1 0 R /Encrypt << /Filter /Standard /V 1 /R 2 >>', $pdf);
    }
}
