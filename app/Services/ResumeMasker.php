<?php

namespace App\Services;

use App\Http\Controllers\PrivateFileController;
use App\Logging\SensitiveDataRedactor;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * The copy of a candidate's resume an interviewer reads (owner, 2026-12-22): it looks like the original, page for page, with
 * every phone number and email address blacked out. The pages are turned into pictures (Ghostscript), the words on them are
 * found twice, from the text of the file (pdftotext, when installed) and by reading the pictures (Tesseract, which also
 * covers scanned resumes and text inside pictures), and the copy is a PDF of the blacked-out pictures only: no text, link or
 * hidden data of the original is left in it. A Word resume is turned into a PDF first (LibreOffice; PhpWord for a .docx).
 *
 * It fails closed: when a program is missing or fails, or the resume has more than MAX_PAGES pages, there is no copy (null),
 * never the original. Nothing is stored: the copy is made in a folder of its own each time and the folder removed after.
 *
 * @phpstan-type Box array{0: float, 1: float, 2: float, 3: float}
 * @phpstan-type Word array{text: string, box: Box}
 */
class ResumeMasker
{
    /** Dots per inch of the pictures: enough for Tesseract to read small print. */
    public const int DPI = 200;

    /** A resume never has more than three or four pages (owner, 2026-12-22); a longer file gets no copy. */
    public const int MAX_PAGES = 10;

    /** Raised when what is blacked out changes, so that every copy made before is made again (MaskedResumes::copyPath()). */
    public const int VERSION = 1;

    /** Pixels the black box reaches past the word on every side. */
    private const int PADDING = 4;

    /** Words that say a phone number follows in the line ("Mobile:", "Ph.", "Tel"). */
    private const string PHONE_LABEL = '(?:tel(?:ephone)?|ph(?:one)?|mob(?:ile)?|cell|contact|whats\s?app|m|t)(?:\s*(?:no|number|num)\.?)?';

    /** Mail services whose name stays readable when Tesseract misses the @ ("ashaverma gmail.com"). */
    private const string MAIL_DOMAIN = '(?:gmail|googlemail|yahoo|ymail|outlook|hotmail|rediffmail|icloud|proton(?:mail)?|aol)\.';

    public function __construct(private WordToPdfConverter $wordToPdf) {}

    /**
     * The masked copy of the resume at $path on the private disk, as PDF bytes, or null when it cannot be made.
     */
    public function mask(string $path): ?string
    {
        return $this->maskContents((string) Storage::disk(PrivateFileController::DISK)->get($path), strtolower(pathinfo($path, PATHINFO_EXTENSION)));
    }

    /**
     * The masked copy of a resume's bytes (a PDF, or a Word file named by $extension), or null when it cannot be made.
     */
    public function maskContents(string $contents, string $extension): ?string
    {
        $folder = sys_get_temp_dir().'/masked-resume-'.Str::uuid();
        File::ensureDirectoryExists($folder);

        try {
            $pdf = $this->asPdf($contents, $extension, $folder);
            $pictures = $pdf === null ? null : $this->pictures($pdf, $folder);

            if ($pictures === null) {
                return null;
            }

            $textLayer = $this->textLayer($pdf, $pictures);
            $pages = [];

            foreach ($pictures as $number => $picture) {
                $read = $this->readPicture($picture);

                if ($read === null) {
                    return null;
                }

                $pages[] = $this->blackOut($picture, self::sensitiveBoxes([...($textLayer[$number] ?? []), ...$read]));
            }

            return self::pdfOfPictures($pages);
        } catch (Throwable $exception) {
            Log::warning('A resume could not be masked for an interviewer.', [
                'error' => SensitiveDataRedactor::text(mb_substr($exception->getMessage(), 0, 300)),
            ]);

            return null;
        } finally {
            File::deleteDirectory($folder);
        }
    }

    /**
     * Whether this server has the programs the copy needs. pdftotext is optional: Tesseract reads every page anyway.
     */
    public function isAvailable(): bool
    {
        return self::program('ghostscript') !== null && self::program('tesseract') !== null;
    }

    /**
     * What this server has of the programs, for ops:resume-masking: where each is and its version, null when not found.
     * Tesseract counts only with its English data, which reads the resumes.
     *
     * @return array<'ghostscript'|'tesseract'|'pdftotext'|'libreoffice', array{path: ?string, version: ?string}>
     */
    public function programs(): array
    {
        $found = fn (?string $path, array $versionArguments, ?callable $usable = null): array => [
            'path' => $path !== null && ($usable === null || $usable($path)) ? $path : null,
            'version' => $path === null ? null : self::version([$path, ...$versionArguments]),
        ];
        $libreOffice = (string) config('services.libreoffice.binary');

        return [
            'ghostscript' => $found(self::program('ghostscript'), ['--version']),
            'tesseract' => $found(self::program('tesseract'), ['--version'], fn (string $path): bool => in_array('eng', array_map(trim(...), explode("\n", Process::timeout(self::timeout())->run([$path, '--list-langs'])->output())), true)),
            'pdftotext' => $found(self::program('pdftotext'), ['-v']),
            'libreoffice' => ['path' => $this->wordToPdf->keepsWordLayout() ? ((new ExecutableFinder)->find($libreOffice) ?? $libreOffice) : null, 'version' => null],
        ];
    }

    /**
     * What Tesseract reads in a PDF, for ops:resume-masking to prove that a copy no longer shows what it hid; null when the
     * programs are missing or fail.
     */
    public function readBack(string $pdf): ?string
    {
        $folder = sys_get_temp_dir().'/masked-resume-check-'.Str::uuid();
        File::ensureDirectoryExists($folder);

        try {
            File::put($folder.'/copy.pdf', $pdf);
            $pictures = $this->pictures($folder.'/copy.pdf', $folder);
            $read = $pictures === null ? [] : array_map($this->readPicture(...), $pictures);

            return $pictures === null || in_array(null, $read, true) ? null : collect($read)->flatten(2)->pluck('text')->implode(' ');
        } finally {
            File::deleteDirectory($folder);
        }
    }

    /**
     * The black boxes for a page: every word with an @, the name and domain of an address whose @ was not read, and every
     * phone number, also when written in groups ("+91 98765 43210", "080-2345 6789") or behind a label ("Ph:9876543210").
     * A number of 10 digits or more is a phone number; one of 7 or more too when a phone label comes before it in the line,
     * or it starts with + or a bracket. Years ("2016 - 2019"), dates and amounts with commas are left alone.
     *
     * @param  list<list<Word>>  $lines  the words of each line, in reading order, with their boxes in pixels
     * @return list<Box>
     */
    public static function sensitiveBoxes(array $lines): array
    {
        $boxes = [];

        foreach ($lines as $words) {
            $words = array_values($words);
            $labelled = false;
            $group = [];

            foreach ($words as $index => $word) {
                $text = trim($word['text']);

                if (self::isEmailPart($text)) {
                    $boxes[] = $word['box'];

                    if ((str_starts_with($text, '@') || preg_match('/^'.self::MAIL_DOMAIN.'/i', $text) === 1) && isset($words[$index - 1])) {
                        $boxes[] = $words[$index - 1]['box'];
                    }

                    if (str_ends_with($text, '@') && isset($words[$index + 1])) {
                        $boxes[] = $words[$index + 1]['box'];
                    }
                }

                if (preg_match('/^'.self::PHONE_LABEL.'\s*[:.\-]/i', $text) === 1 || preg_match('/^'.self::PHONE_LABEL.'$/i', $text) === 1) {
                    $labelled = true;
                }

                if (self::hasPhoneInside($text)) {
                    $boxes[] = $word['box'];
                }

                if (self::phoneDigits($text) !== null) {
                    $group[] = $word;

                    if (preg_match('/[,;]$/', $text) !== 1) {
                        continue;
                    }
                }

                array_push($boxes, ...self::phoneBox($group, $labelled));
                $group = [];
            }

            array_push($boxes, ...self::phoneBox($group, $labelled));
        }

        return $boxes;
    }

    /**
     * A PDF of the pictures, one page each, sized as the original pages.
     *
     * @param  list<array{jpeg: string, width: int, height: int}>  $pages
     */
    public static function pdfOfPictures(array $pages): string
    {
        $objects = [1 => '', 2 => ''];
        $kids = [];

        foreach ($pages as $page) {
            $width = sprintf('%.2F', $page['width'] * 72 / self::DPI);
            $height = sprintf('%.2F', $page['height'] * 72 / self::DPI);
            $draw = "q {$width} 0 0 {$height} 0 0 cm /Im0 Do Q";
            $picture = count($objects) + 1;

            $objects[$picture] = "<< /Type /XObject /Subtype /Image /Width {$page['width']} /Height {$page['height']} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ".strlen($page['jpeg'])." >>\nstream\n{$page['jpeg']}\nendstream";
            $objects[$picture + 1] = '<< /Length '.strlen($draw)." >>\nstream\n{$draw}\nendstream";
            $objects[$picture + 2] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$width} {$height}] /Resources << /XObject << /Im0 {$picture} 0 R >> >> /Contents ".($picture + 1).' 0 R >>';
            $kids[] = ($picture + 2).' 0 R';
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach ($objects as $number => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= "{$number} 0 obj\n{$body}\nendobj\n";
        }

        $table = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n".'0000000000 65535 f '."\n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf('%010d 00000 n ', $offset)."\n";
        }

        return $pdf.'trailer'."\n".'<< /Size '.(count($objects) + 1).' /Root 1 0 R >>'."\n".'startxref'."\n{$table}\n%%EOF\n";
    }

    /**
     * The resume as a PDF file in the folder, or null for a file that is neither a PDF nor a Word document.
     */
    private function asPdf(string $bytes, string $extension, string $folder): ?string
    {
        $pdf = $folder.'/resume.pdf';

        if (str_starts_with($bytes, '%PDF')) {
            File::put($pdf, $bytes);

            return $pdf;
        }

        if (! in_array($extension, ['doc', 'docx'], true)) {
            return null;
        }

        $word = $folder.'/resume.'.$extension;
        File::put($word, $bytes);
        $converted = $this->wordToPdf->convertWithLibreOffice($word) ?? ($extension === 'docx' ? $this->wordToPdf->convertWithPhpWord($word) : null);

        if ($converted === null || ! str_starts_with($converted, '%PDF')) {
            return null;
        }

        File::put($pdf, $converted);

        return $pdf;
    }

    /**
     * The pages as PNG pictures, by page number, or null when Ghostscript is missing or fails, or the resume is too long.
     *
     * @return array<int, string>|null
     */
    private function pictures(string $pdf, string $folder): ?array
    {
        $ghostscript = self::program('ghostscript');

        if ($ghostscript === null || self::program('tesseract') === null) {
            return null;
        }

        $result = Process::timeout(self::timeout())->run([
            $ghostscript, '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sDEVICE=png16m', '-r'.self::DPI,
            '-dTextAlphaBits=4', '-dGraphicsAlphaBits=4', '-dFirstPage=1', '-dLastPage='.(self::MAX_PAGES + 1),
            '-sOutputFile='.$folder.'/page-%03d.png', $pdf,
        ]);

        $files = glob($folder.'/page-*.png') ?: [];
        sort($files);

        if (! $result->successful() || $files === [] || count($files) > self::MAX_PAGES) {
            return null;
        }

        return array_combine(range(1, count($files)), $files);
    }

    /**
     * The words of the file's own text, by page, in the pictures' pixels; none when pdftotext is not installed or fails.
     *
     * @param  array<int, string>  $pictures
     * @return array<int, list<list<Word>>>
     */
    private function textLayer(string $pdf, array $pictures): array
    {
        $pdftotext = self::program('pdftotext');

        if ($pdftotext === null) {
            return [];
        }

        $result = Process::timeout(self::timeout())->run([$pdftotext, '-q', '-bbox-layout', '-f', '1', '-l', (string) self::MAX_PAGES, $pdf, '-']);

        if (! $result->successful()) {
            return [];
        }

        preg_match_all('/<page width="([\d.]+)" height="([\d.]+)">(.*?)<\/page>/s', $result->output(), $pages, PREG_SET_ORDER);
        $layer = [];

        foreach ($pages as $index => [, $pageWidth, , $content]) {
            $picture = $pictures[$index + 1] ?? null;

            if ($picture === null || (float) $pageWidth <= 0) {
                continue;
            }

            $scale = (int) getimagesize($picture)[0] / (float) $pageWidth;
            preg_match_all('/<line[^>]*>(.*?)<\/line>/s', $content, $lines);

            foreach ($lines[1] as $line) {
                preg_match_all('/<word xMin="([\d.]+)" yMin="([\d.]+)" xMax="([\d.]+)" yMax="([\d.]+)">(.*?)<\/word>/s', $line, $words, PREG_SET_ORDER);

                $layer[$index + 1][] = array_map(fn (array $word): array => [
                    'text' => html_entity_decode($word[5], ENT_QUOTES | ENT_XML1),
                    'box' => [(float) $word[1] * $scale, (float) $word[2] * $scale, (float) $word[3] * $scale, (float) $word[4] * $scale],
                ], $words);
            }
        }

        return $layer;
    }

    /**
     * The words Tesseract reads in the picture, line by line, or null when it fails.
     *
     * @return list<list<Word>>|null
     */
    private function readPicture(string $picture): ?array
    {
        $result = Process::timeout(self::timeout())->run([(string) self::program('tesseract'), $picture, '-', 'tsv']);

        if (! $result->successful()) {
            return null;
        }

        $lines = [];

        foreach (preg_split('/\R/', $result->output()) ?: [] as $row) {
            $cell = explode("\t", $row);

            if (count($cell) < 12 || $cell[0] !== '5' || trim($cell[11]) === '') {
                continue;
            }

            [$left, $top, $width, $height] = array_map(floatval(...), array_slice($cell, 6, 4));
            $lines["{$cell[2]}.{$cell[3]}.{$cell[4]}"][] = ['text' => $cell[11], 'box' => [$left, $top, $left + $width, $top + $height]];
        }

        return array_values($lines);
    }

    /**
     * @param  list<Box>  $boxes
     * @return array{jpeg: string, width: int, height: int}
     */
    private function blackOut(string $picture, array $boxes): array
    {
        $image = imagecreatefrompng($picture);
        throw_if($image === false, RuntimeException::class, 'A page picture could not be opened.');

        $black = (int) imagecolorallocate($image, 0, 0, 0);

        foreach ($boxes as [$left, $top, $right, $bottom]) {
            imagefilledrectangle($image, (int) floor($left) - self::PADDING, (int) floor($top) - self::PADDING, (int) ceil($right) + self::PADDING, (int) ceil($bottom) + self::PADDING, $black);
        }

        $jpeg = $picture.'.jpg';
        imagejpeg($image, $jpeg, 80);

        return ['jpeg' => (string) file_get_contents($jpeg), 'width' => imagesx($image), 'height' => imagesy($image)];
    }

    private static function isEmailPart(string $text): bool
    {
        return str_contains($text, '@')
            || preg_match('/[\w.\-]+\s?(?:\(at\)|\[at\])\s?[\w\-]+\.[a-z]{2,}/i', $text) === 1
            || preg_match('/(?:^|[\w.\-]{2,}[©®])'.self::MAIL_DOMAIN.'[a-z.]{2,}$/iu', $text) === 1;
    }

    /**
     * A word that is a phone number by itself, with letters around it ("Ph:9876543210", "9876543210/9123456780").
     */
    private static function hasPhoneInside(string $text): bool
    {
        preg_match_all('/\+?\d[\d ().\-–\/]*\d/u', $text, $runs);

        return collect($runs[0])->contains(fn (string $run): bool => preg_match_all('/\d/', $run) >= 10);
    }

    /**
     * The digits of a word that may be (part of) a phone number, with what Tesseract reads for a digit put right
     * ("98765 4321O"), "" for a dash between groups, or null for any other word: one with letters, a comma inside, or a date.
     */
    private static function phoneDigits(string $text): ?string
    {
        $text = (string) preg_replace('/^'.self::PHONE_LABEL.'\s*[:.\-]\s*/i', '', $text);

        if (in_array($text, ['-', '–', '—', '/'], true)) {
            return '';
        }

        if (preg_match('/^\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}[,;.]?$|^\d{1,2}[\/.\-](?:19|20)\d{2}[,;.]?$|^(?:19|20)\d{2}\s*[\-–]\s*(?:19|20)\d{2}[,;.]?$/', $text) === 1) {
            return null;
        }

        $core = str_replace(['(', ')', '-', '–', '—', '.', '/'], '', (string) preg_replace('/^\++|[,;:]+$/', '', $text));

        if ($core === '' || preg_match('/^[0-9OoIl|SB]+$/', $core) !== 1) {
            return null;
        }

        $real = preg_match_all('/\d/', $core);

        return $real === 0 || $real * 2 < strlen($core) ? null : strtr($core, ['O' => '0', 'o' => '0', 'I' => '1', 'l' => '1', '|' => '1', 'S' => '5', 'B' => '8']);
    }

    /**
     * One box over a group of words that together make a phone number, or none.
     *
     * @param  list<Word>  $group
     * @return list<Box>
     */
    private static function phoneBox(array $group, bool $labelled): array
    {
        $parts = array_values(array_filter(array_map(fn (array $word): string => (string) self::phoneDigits(trim($word['text'])), $group), fn (string $digits): bool => $digits !== ''));
        $digits = strlen(implode('', $parts));
        $first = ltrim(trim($group[0]['text'] ?? ''));
        $marked = $labelled || str_starts_with($first, '+') || collect($group)->contains(fn (array $word): bool => str_contains($word['text'], '('));
        $years = $parts !== [] && collect($parts)->every(fn (string $part): bool => preg_match('/^(?:19[5-9]\d|20\d\d)$/', $part) === 1);

        if ($years || $digits < ($marked ? 7 : 10)) {
            return [];
        }

        return [[
            min(array_map(fn (array $word): float => $word['box'][0], $group)),
            min(array_map(fn (array $word): float => $word['box'][1], $group)),
            max(array_map(fn (array $word): float => $word['box'][2], $group)),
            max(array_map(fn (array $word): float => $word['box'][3], $group)),
        ]];
    }

    private static function program(string $name): ?string
    {
        $binary = (string) config("services.resume_masking.{$name}");

        if ($binary === '') {
            return null;
        }

        $path = str_contains($binary, DIRECTORY_SEPARATOR) ? $binary : (new ExecutableFinder)->find($binary);

        return $path !== null && is_file($path) && is_executable($path) ? $path : null;
    }

    /**
     * The first line a program prints about its version ("GPL Ghostscript 10.06.0", "tesseract 5.5.0"), or null.
     *
     * @param  list<string>  $command
     */
    private static function version(array $command): ?string
    {
        $result = Process::timeout(self::timeout())->run($command);
        $line = trim(strtok($result->output().$result->errorOutput(), "\n") ?: '');

        return $result->successful() && $line !== '' ? $line : null;
    }

    private static function timeout(): int
    {
        return (int) config('services.resume_masking.timeout');
    }
}
