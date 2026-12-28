<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Takes some pages out of a stored PDF into a file of their own, with Ghostscript (the program ResumeMasker uses). Where it
 * is not installed, or the file cannot be read, there is no such file and the caller keeps the whole one.
 */
class PdfPages
{
    private const string DISK = 'local';

    /**
     * @param  string  $path  the stored PDF
     * @param  string  $target  where the pages are stored
     * @return bool whether they were; false also when the PDF has no such pages
     */
    public function extract(string $path, int $from, int $to, string $target): bool
    {
        $ghostscript = self::ghostscript();
        $disk = Storage::disk(self::DISK);

        if ($ghostscript === null || $from < 1 || $to < $from) {
            return false;
        }

        $input = (string) tempnam(sys_get_temp_dir(), 'pages-in');
        $output = (string) tempnam(sys_get_temp_dir(), 'pages-out');

        try {
            file_put_contents($input, $disk->readStream($path));

            $result = Process::timeout((int) config('services.resume_masking.timeout'))->run([
                $ghostscript, '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sDEVICE=pdfwrite',
                "-dFirstPage={$from}", "-dLastPage={$to}", "-sOutputFile={$output}", $input,
            ]);

            // Past the last page Ghostscript only says so, and writes an empty document.
            if (! $result->successful() || str_contains($result->output(), 'No pages will be processed') || filesize($output) === 0) {
                return false;
            }

            return $disk->put($target, (string) file_get_contents($output));
        } catch (Throwable $e) {
            report($e);

            return false;
        } finally {
            @unlink($input);
            @unlink($output);
        }
    }

    public static function ghostscript(): ?string
    {
        $binary = (string) config('services.resume_masking.ghostscript');

        return $binary === '' ? null : (new ExecutableFinder)->find($binary);
    }
}
