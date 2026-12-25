<?php

namespace App\Services;

use App\Logging\SensitiveDataRedactor;
use App\Services\Salary\WordSalaryLetter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Writer\PDF;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;
use ZipArchive;

/**
 * Converts a filled Word offer letter to the PDF candidates receive. Headless LibreOffice keeps the
 * Word layout exactly; when it is not installed or fails, PhpWord's own DomPDF writer is used so the
 * candidate still gets a PDF, with simpler formatting. That writer leaves out headers, so the watermark a letter has in
 * them (WordSalaryLetter::addWatermark()) is put on its pages again.
 */
class WordToPdfConverter
{
    /** Dots of a screen in an inch, which is also how a picture without a size of its own is shown. */
    private const int SCREEN_DOTS = 96;

    /** How long LibreOffice may take, in seconds, when that is less than the setting. */
    private ?int $timeout = null;

    /**
     * The same converter, for somebody who waits for the letter: after this many seconds the simpler PDF is made instead.
     */
    public function within(int $seconds): static
    {
        $converter = clone $this;
        $converter->timeout = $seconds;

        return $converter;
    }

    public function convert(string $docxPath): string
    {
        return $this->convertWithLibreOffice($docxPath) ?? $this->convertWithPhpWord($docxPath);
    }

    /**
     * Whether this server has LibreOffice with Writer, the part that opens Word files. LibreOffice can be installed
     * without it, and then every letter falls back to the simpler PDF.
     */
    public function keepsWordLayout(): bool
    {
        $binary = (string) config('services.libreoffice.binary');
        $path = str_contains($binary, DIRECTORY_SEPARATOR) ? $binary : (new ExecutableFinder)->find($binary);

        if ($path === null || ! is_file($path)) {
            return false;
        }

        $program = dirname((string) realpath($path));

        // On a Mac the libraries are in a folder beside the program's.
        return [...(glob("{$program}/*swlo.*") ?: []), ...(glob("{$program}/../Frameworks/*swlo.*") ?: [])] !== [];
    }

    public function convertWithLibreOffice(string $docxPath): ?string
    {
        $outputDirectory = sys_get_temp_dir().'/offer-letter-pdf-'.Str::uuid();
        File::ensureDirectoryExists($outputDirectory);

        try {
            $result = Process::timeout(min($this->timeout ?? PHP_INT_MAX, (int) config('services.libreoffice.timeout')))->run([
                (string) config('services.libreoffice.binary'),
                '-env:UserInstallation=file://'.$outputDirectory.'/profile',
                '--headless',
                '--convert-to',
                'pdf',
                '--outdir',
                $outputDirectory,
                $docxPath,
            ]);

            $pdfPath = $outputDirectory.'/'.pathinfo($docxPath, PATHINFO_FILENAME).'.pdf';

            if (! $result->successful() || ! is_file($pdfPath)) {
                Log::warning('LibreOffice could not convert an offer letter to PDF; using the PhpWord fallback.', [
                    // SaaS-7 (S7-10): LibreOffice's stderr can quote paths and document text.
                    'error' => SensitiveDataRedactor::text(mb_substr($result->errorOutput(), 0, 300)),
                ]);

                return null;
            }

            return (string) file_get_contents($pdfPath);
        } catch (Throwable $exception) {
            Log::warning('LibreOffice is unavailable for offer letter PDFs; using the PhpWord fallback.', [
                'error' => SensitiveDataRedactor::text(mb_substr($exception->getMessage(), 0, 300)),
            ]);

            return null;
        } finally {
            File::deleteDirectory($outputDirectory);
        }
    }

    public function convertWithPhpWord(string $docxPath): string
    {
        Settings::setPdfRendererName(Settings::PDF_RENDERER_DOMPDF);
        Settings::setPdfRendererPath(base_path('vendor/dompdf/dompdf'));

        $pdfPath = sys_get_temp_dir().'/offer-letter-'.Str::uuid().'.pdf';

        // PhpWord escapes the text as it reads the file. Filling a letter leaves escaping on for the whole
        // process, and escaped twice a name like D'Souza is printed as D&#039;Souza.
        $escaping = Settings::isOutputEscapingEnabled();
        Settings::setOutputEscapingEnabled(false);

        try {
            /** @var PDF $writer */
            $writer = IOFactory::createWriter(IOFactory::load($docxPath), 'PDF');
            $watermark = $this->watermarkOf($docxPath);
            $writer->getRenderer()->setEditCallback(fn (string $html): string => $this->withWatermark($this->withPicturesInTheirSize($this->withCurrencySignFont($html)), $watermark));
            $writer->save($pdfPath);

            return (string) file_get_contents($pdfPath);
        } finally {
            Settings::setOutputEscapingEnabled($escaping);
            File::delete($pdfPath);
        }
    }

    /**
     * The words of the watermark the letter has in a header, or null for a letter without one.
     */
    private function watermarkOf(string $docxPath): ?string
    {
        $letter = new ZipArchive;

        if ($letter->open($docxPath) !== true) {
            return null;
        }

        try {
            for ($index = 0; $index < $letter->numFiles; $index++) {
                $part = (string) $letter->getNameIndex($index);

                if (preg_match('#^word/header\d*\.xml$#', $part) && preg_match('/name="'.preg_quote(WordSalaryLetter::WATERMARK_NAME, '/').'" descr="([^"]*)"/', (string) $letter->getFromIndex($index), $found)) {
                    return html_entity_decode($found[1], ENT_XML1 | ENT_QUOTES, 'UTF-8');
                }
            }

            return null;
        } finally {
            $letter->close();
        }
    }

    private function withWatermark(string $html, ?string $watermark): string
    {
        return $watermark === null ? $html : (preg_replace_callback('/<body\b[^>]*>/i', fn (array $body): string => $body[0].LetterWatermark::html($watermark), $html, 1) ?? $html);
    }

    /**
     * The PDF's built-in fonts have no ₹ and print "?" for it. DejaVu Sans, which ships with DomPDF, is
     * added behind every font, so only the signs the first font lacks are taken from it. "serif" stays in
     * between: it is what DomPDF uses for a Word font it does not know.
     */
    private function withCurrencySignFont(string $html): string
    {
        return (string) preg_replace("/font-family:\s*([^;}\"]+)/i", "font-family: $1, serif, 'DejaVu Sans'", $html);
    }

    /**
     * PhpWord forgets how large a picture is in the letter. One that says how many of its dots make an inch, as the
     * signatures do (SignaturePicture), is shown in that size; the others stay as they are.
     */
    private function withPicturesInTheirSize(string $html): string
    {
        return preg_replace_callback('/(<img border="0" style=")[^"]*(" src="data:image\/png;base64,([^"]++)")/', function (array $found): string {
            $picture = @imagecreatefromstring((string) base64_decode($found[3]));
            $dots = $picture !== false ? imageresolution($picture)[0] : self::SCREEN_DOTS;
            $size = fn (int $side): string => round($side * self::SCREEN_DOTS / $dots).'px';

            return $dots > self::SCREEN_DOTS
                ? "{$found[1]}width: {$size(imagesx($picture))}; height: {$size(imagesy($picture))};{$found[2]}"
                : $found[0];
        }, $html) ?? $html;
    }
}
