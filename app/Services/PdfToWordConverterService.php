<?php

namespace App\Services;

use App\Services\DocumentConverterService;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Converts uploaded PDF files to editable DOCX documents.
 *
 * Conversion strategy (tried in order):
 *
 *  1. pdfplumber-based Python script  (scripts/pdf_to_docx.py)
 *       — reconstructs ruled tables as real editable Word tables, groups prose
 *         into proper paragraphs, preserves reading order, no text-boxes
 *       — requires only: python + pip install pdfplumber
 *       — pdfplumber depends on pdfminer.six + Pillow (all pure-Python), so it
 *         has zero dependency on lxml / python-docx and does NOT trigger the
 *         Python 3.15 lxml C-extension crash (0xC0000005)
 *
 *  2. LibreOffice fallback  (--infilter="writer_pdf_import")
 *       — always available when LibreOffice is installed
 *       — produces fixed-position text-boxes rather than flowing text, but
 *         still returns a valid, openable .docx
 *
 * Existing public method signatures, validation, upload limits, temp-file
 * cleanup, and download behaviour are ALL preserved unchanged.
 */
class PdfToWordConverterService
{
    // Path to the Python conversion script, relative to the project root
    private const PYTHON_SCRIPT = 'scripts/pdf_to_docx.py';

    public function __construct(
        protected DocumentConverterService $loService
    ) {}

    /** Returns true when at least one conversion engine is available. */
    public function isAvailable(): bool
    {
        return $this->findPython() !== null || $this->loService->isAvailable();
    }

    /**
     * Convert an uploaded PDF to a DOCX document.
     *
     * @param  UploadedFile  $file
     * @return array{content: string, original_name: string, docx_name: string}
     *
     * @throws Exception
     */
    public function convertToDocx(UploadedFile $file): array
    {
        // ── Validation (identical to original) ───────────────────────────────
        $originalClientName = $file->getClientOriginalName();
        $extension          = strtolower($file->getClientOriginalExtension());

        if ($extension !== 'pdf') {
            throw new Exception('Unsupported file type. Only .pdf files can be converted.');
        }

        $mimeType = $file->getMimeType();
        if ($mimeType !== null && ! in_array($mimeType, ['application/pdf', 'application/x-pdf'], true)) {
            throw new Exception('The uploaded file does not appear to be a valid PDF.');
        }

        $tmpPath = $file->getRealPath();
        if ($tmpPath !== false && is_file($tmpPath)) {
            $handle = @fopen($tmpPath, 'rb');
            if ($handle) {
                $header = fread($handle, 5);
                fclose($handle);
                if ($header !== '%PDF-') {
                    throw new Exception(
                        'The uploaded file is not a valid PDF (invalid header). '
                        . 'Password-protected PDFs are not supported.'
                    );
                }
            }
        }

        // ── Temp directories (identical to original) ──────────────────────────
        $uuid        = (string) Str::uuid();
        $baseTempDir = storage_path('app' . DIRECTORY_SEPARATOR . 'temp_conversions');
        $workDir     = $baseTempDir . DIRECTORY_SEPARATOR . $uuid;

        $profileBaseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lo_profiles';
        @mkdir($profileBaseDir, 0755, true);
        $profileDir = $profileBaseDir . DIRECTORY_SEPARATOR . $uuid;

        if (! is_dir($workDir) && ! mkdir($workDir, 0755, true) && ! is_dir($workDir)) {
            throw new Exception('Failed to create temporary work directory for conversion.');
        }
        if (! is_dir($profileDir) && ! mkdir($profileDir, 0755, true) && ! is_dir($profileDir)) {
            throw new Exception('Failed to create temporary profile directory for conversion.');
        }

        $inputFileName    = 'document.pdf';
        $inputFilePath    = $workDir . DIRECTORY_SEPARATOR . $inputFileName;
        $expectedDocxPath = $workDir . DIRECTORY_SEPARATOR . 'document.docx';

        try {
            $file->move($workDir, $inputFileName);

            if (! file_exists($inputFilePath)) {
                throw new Exception('Uploaded file could not be saved to the conversion workspace.');
            }

            // ── Choose engine ─────────────────────────────────────────────────
            $pythonBin = $this->findPython();

            if ($pythonBin !== null) {
                // Primary: PyMuPDF Python script (better quality, no lxml needed)
                $this->runPythonConverter($pythonBin, $inputFilePath, $expectedDocxPath);
            } elseif ($this->loService->isAvailable()) {
                // Fallback: LibreOffice (always produces a valid .docx)
                Log::info('PdfToWordConverterService: Python/PyMuPDF not found, falling back to LibreOffice.');
                $binaryPath = $this->loService->getLibreOfficeBinary();
                [$exitCode, $stdout, $stderr] = $this->runLibreOfficePdfToDocx(
                    $binaryPath, $workDir, $profileDir, $inputFilePath
                );
                if (! file_exists($expectedDocxPath) || filesize($expectedDocxPath) === 0) {
                    $detail = trim($stderr . ' ' . $stdout);
                    throw new Exception(
                        'LibreOffice could not convert the PDF to Word format. '
                        . ($detail !== ''
                            ? 'Details: ' . $detail
                            : 'No output file was generated (exit code ' . $exitCode . ').')
                    );
                }
            } else {
                throw new Exception(
                    'No conversion engine is available. '
                    . 'Please install Python + PyMuPDF (pip install pymupdf) or LibreOffice.'
                );
            }

            // ── Read and validate output ─────────────────────────────────────
            if (! file_exists($expectedDocxPath) || filesize($expectedDocxPath) === 0) {
                throw new Exception('No output file was generated by the conversion engine.');
            }

            $docxContent = file_get_contents($expectedDocxPath);
            if ($docxContent === false || strlen($docxContent) === 0) {
                throw new Exception('The converted Word file could not be read or is empty.');
            }

            if (substr($docxContent, 0, 2) !== 'PK') {
                throw new Exception(
                    'The output file does not appear to be a valid Word document. '
                    . 'Conversion may have partially failed.'
                );
            }

            $baseName = pathinfo($originalClientName, PATHINFO_FILENAME);
            $docxName = ($baseName !== '' ? $baseName : 'document') . '.docx';

            return [
                'content'       => $docxContent,
                'original_name' => $originalClientName,
                'docx_name'     => $docxName,
            ];
        } finally {
            $this->removeDirectoryRecursively($workDir);
            $this->removeDirectoryRecursively($profileDir);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Engine 1: PyMuPDF Python script
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Locate the Python executable on the current OS.
     * Returns the absolute path or null if Python is not found.
     */
    protected function findPython(): ?string
    {
        // Allow override via environment variable
        $envPython = env('PYTHON_BINARY');
        if ($envPython && is_file($envPython) && is_executable($envPython)) {
            return $envPython;
        }

        // Common executable names to try
        $candidates = PHP_OS_FAMILY === 'Windows'
            ? ['python', 'python3', 'py']
            : ['python3', 'python'];

        foreach ($candidates as $cmd) {
            $found = $this->whichCommand($cmd);
            if ($found !== null) {
                // Verify the required conversion library is importable
                if ($this->hasConversionLibrary($found)) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * Check whether the required PDF-to-DOCX library (pdfplumber) is available
     * for the given Python binary.
     */
    protected function hasConversionLibrary(string $pythonBin): bool
    {
        $check = PHP_OS_FAMILY === 'Windows'
            ? sprintf('"%s" -c "import pdfplumber" 2>nul', $pythonBin)
            : sprintf('"%s" -c "import pdfplumber" 2>/dev/null', $pythonBin);

        @exec($check, $out, $code);
        return $code === 0;
    }

    /**
     * Run the PyMuPDF conversion script.
     * On Windows uses the bat/sentinel pattern to avoid handle-inheritance.
     *
     * @throws Exception on conversion failure or timeout
     */
    protected function runPythonConverter(
        string $pythonBin,
        string $inputPdf,
        string $outputDocx
    ): void {
        $scriptPath = base_path(self::PYTHON_SCRIPT);

        if (! file_exists($scriptPath)) {
            throw new Exception(
                'PDF conversion script not found: ' . self::PYTHON_SCRIPT
            );
        }

        $workDir      = dirname($inputPdf);
        $stdoutPath   = $workDir . DIRECTORY_SEPARATOR . 'py_stdout.txt';
        $stderrPath   = $workDir . DIRECTORY_SEPARATOR . 'py_stderr.txt';
        $doneFlagPath = $workDir . DIRECTORY_SEPARATOR . 'py_done.txt';

        if (PHP_OS_FAMILY !== 'Windows') {
            // Linux / Docker: proc_open works fine
            $cmd = sprintf(
                '"%s" "%s" "%s" "%s"',
                $pythonBin, $scriptPath, $inputPdf, $outputDocx
            );
            $descriptors = [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $stdoutPath, 'w'],
                2 => ['file', $stderrPath, 'w'],
            ];
            $proc = proc_open($cmd, $descriptors, $pipes, $workDir);
            if (! is_resource($proc)) {
                throw new Exception('Failed to start the Python conversion process.');
            }
            $timeout  = 120;
            $deadline = time() + $timeout;
            $status   = [];
            while (time() < $deadline) {
                usleep(200000);
                $status = proc_get_status($proc);
                if (! $status['running']) {
                    break;
                }
            }
            $ec = proc_close($proc);
            if ($ec === -1) {
                $ec = $status['exitcode'] ?? -1;
            }
            if (! empty($status['running'])) {
                throw new Exception('Python conversion timed out after ' . $timeout . ' seconds.');
            }
            if ($ec !== 0) {
                $errMsg = file_exists($stderrPath)
                    ? trim((string) file_get_contents($stderrPath))
                    : "exit code $ec";
                throw new Exception('Python conversion failed: ' . $errMsg);
            }
            return;
        }

        // ── Windows: bat/sentinel pattern (avoids handle-inheritance crash) ────
        $batPath = $workDir . DIRECTORY_SEPARATOR . 'py_run.bat';
        $bat  = "@echo off\r\n";
        $bat .= sprintf(
            "\"%s\" \"%s\" \"%s\" \"%s\" > \"%s\" 2> \"%s\"\r\n",
            $pythonBin, $scriptPath, $inputPdf, $outputDocx, $stdoutPath, $stderrPath
        );
        $bat .= "echo done > \"{$doneFlagPath}\"\r\n";
        file_put_contents($batPath, $bat);

        $handle = popen('cmd.exe /C "' . $batPath . '" 2>nul', 'r');
        if ($handle) {
            while (! feof($handle)) {
                fread($handle, 512);
            }
            pclose($handle);
        }

        $timeout  = 120;
        $deadline = time() + $timeout;
        while (! file_exists($doneFlagPath) && time() < $deadline) {
            usleep(300000);
        }

        if (! file_exists($doneFlagPath)) {
            throw new Exception('Python conversion timed out after ' . $timeout . ' seconds.');
        }

        // Check for errors reported by the script
        $stderr = file_exists($stderrPath) ? trim((string) file_get_contents($stderrPath)) : '';
        if ($stderr !== '' && ! file_exists($outputDocx)) {
            throw new Exception('Python conversion failed: ' . $stderr);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Engine 2: LibreOffice fallback (unchanged from original)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Run LibreOffice headless PDF→DOCX conversion.
     * Preserved from the original implementation.
     *
     * @return array{int, string, string}  [exitCode, stdout, stderr]
     */
    protected function runLibreOfficePdfToDocx(
        string $binaryPath,
        string $workDir,
        string $profileDir,
        string $inputFile
    ): array {
        $profileUrl   = 'file:///' . str_replace('\\', '/', $profileDir);
        $stdoutPath   = $workDir . DIRECTORY_SEPARATOR . 'lo_stdout.txt';
        $stderrPath   = $workDir . DIRECTORY_SEPARATOR . 'lo_stderr.txt';
        $doneFlagPath = $workDir . DIRECTORY_SEPARATOR . 'lo_done.txt';

        if (PHP_OS_FAMILY !== 'Windows') {
            $descriptors = [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $stdoutPath, 'w'],
                2 => ['file', $stderrPath, 'w'],
            ];
            $loDir       = dirname($binaryPath);
            $currentPath = getenv('PATH') ?: '';
            $cmd = sprintf(
                '"%s" "-env:UserInstallation=%s" --headless --norestore --nofirststartwizard'
                . ' --infilter="writer_pdf_import"'
                . ' --convert-to "docx:MS Word 2007 XML"'
                . ' --outdir "%s" "%s"',
                $binaryPath, $profileUrl, $workDir, $inputFile
            );
            $env  = ['PATH' => $loDir . ':' . $currentPath, 'SAL_USE_VCLPLUGIN' => 'svp'];
            $proc = proc_open($cmd, $descriptors, $pipes, $workDir, $env);
            if (! is_resource($proc)) {
                throw new Exception('Failed to start the LibreOffice process.');
            }
            $timeout  = 120;
            $deadline = time() + $timeout;
            $status   = [];
            while (time() < $deadline) {
                usleep(250000);
                $status = proc_get_status($proc);
                if (! $status['running']) {
                    break;
                }
            }
            $ec = proc_close($proc);
            if ($ec === -1) {
                $ec = $status['exitcode'] ?? -1;
            }
            if (! empty($status['running'])) {
                throw new Exception('LibreOffice conversion timed out after ' . $timeout . ' seconds.');
            }

            return [
                $ec,
                file_exists($stdoutPath) ? (string) file_get_contents($stdoutPath) : '',
                file_exists($stderrPath) ? (string) file_get_contents($stderrPath) : '',
            ];
        }

        // Windows bat/sentinel path
        $loDir       = dirname($binaryPath);
        $currentPath = getenv('PATH') ?: getenv('Path') ?: '';
        $pathEnv     = $loDir . ';' . $currentPath;
        $batPath     = $workDir . DIRECTORY_SEPARATOR . 'lo_run.bat';

        $bat  = "@echo off\r\n";
        $bat .= "SET PATH={$pathEnv}\r\n";
        $bat .= "SET SAL_USE_VCLPLUGIN=svp\r\n";
        $bat .= sprintf(
            "\"%s\" \"-env:UserInstallation=%s\" --headless --norestore --nofirststartwizard"
            . " --infilter=\"writer_pdf_import\""
            . " --convert-to \"docx:MS Word 2007 XML\""
            . " --outdir \"%s\" \"%s\" > \"%s\" 2> \"%s\"\r\n",
            $binaryPath, $profileUrl, $workDir, $inputFile, $stdoutPath, $stderrPath
        );
        $bat .= "echo done > \"{$doneFlagPath}\"\r\n";

        file_put_contents($batPath, $bat);

        $handle = popen('cmd.exe /C "' . $batPath . '" 2>nul', 'r');
        if ($handle) {
            while (! feof($handle)) {
                fread($handle, 512);
            }
            pclose($handle);
        }

        $timeout  = 120;
        $deadline = time() + $timeout;
        while (! file_exists($doneFlagPath) && time() < $deadline) {
            usleep(300000);
        }

        if (! file_exists($doneFlagPath)) {
            @shell_exec('taskkill /F /IM soffice.exe 2>nul');
            throw new Exception('LibreOffice conversion timed out after ' . $timeout . ' seconds.');
        }

        return [
            0,
            file_exists($stdoutPath) ? trim((string) file_get_contents($stdoutPath)) : '',
            file_exists($stderrPath) ? trim((string) file_get_contents($stderrPath)) : '',
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Locate an executable in PATH using `where` (Windows) or `which` (Linux).
     */
    protected function whichCommand(string $cmd): ?string
    {
        $lookupCmd = PHP_OS_FAMILY === 'Windows'
            ? "where.exe {$cmd} 2>nul"
            : "which {$cmd} 2>/dev/null";

        $output = @shell_exec($lookupCmd);
        if ($output) {
            $lines = array_filter(array_map('trim', explode("\n", $output)));
            foreach ($lines as $line) {
                if ($line !== '' && (PHP_OS_FAMILY === 'Windows' || is_executable($line))) {
                    return $line;
                }
            }
        }
        return null;
    }

    protected function removeDirectoryRecursively(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = @scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectoryRecursively($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
