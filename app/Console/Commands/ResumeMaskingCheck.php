<?php

namespace App\Console\Commands;

use App\Services\MaskedResumes;
use App\Services\ResumeMasker;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Whether this server can make the copy of a resume that an interviewer reads (ResumeMasker; owner, 2026-12-22): which of
 * the programs it uses are installed, the line that installs the missing ones, and a sample resume masked and read back,
 * so that a phone number or email still showing is caught here and not by an interviewer, and who makes the copies ahead
 * on this server (MaskedResumes::maker()). It installs nothing (that is for the server's administrator, with sudo) and
 * stores nothing; exit 1 while interviewers cannot get the copy.
 */
#[Signature('ops:resume-masking')]
#[Description('Check the programs that hide phone numbers and emails in the interviewer\'s copy of a resume, and try a sample')]
class ResumeMaskingCheck extends Command
{
    /**
     * @var array<'ghostscript'|'tesseract'|'pdftotext'|'libreoffice', array{label: string, use: string, needed: bool, apt: string, dnf: string}>
     */
    private const array PROGRAMS = [
        'ghostscript' => ['label' => 'Ghostscript', 'use' => 'turns each page into a picture', 'needed' => true, 'apt' => 'ghostscript', 'dnf' => 'ghostscript'],
        'tesseract' => ['label' => 'Tesseract, English', 'use' => 'reads the pictures, scanned resumes too', 'needed' => true, 'apt' => 'tesseract-ocr tesseract-ocr-eng', 'dnf' => 'tesseract tesseract-langpack-eng'],
        'pdftotext' => ['label' => 'pdftotext (poppler-utils)', 'use' => 'finds the words of typed PDFs exactly (optional)', 'needed' => false, 'apt' => 'poppler-utils', 'dnf' => 'poppler-utils'],
        'libreoffice' => ['label' => 'LibreOffice Writer', 'use' => 'opens .doc resumes, keeps the look of .docx (optional)', 'needed' => false, 'apt' => 'libreoffice-writer-nogui', 'dnf' => 'libreoffice-writer'],
    ];

    /** The sample resume: the name and the years must stay readable in the copy, the phone number and the email not. */
    private const string SAMPLE = '<h1>Sample Candidate</h1><p>Phone: +91 98765 43210</p><p>Email: sample.candidate@example.com</p><p>Example Travels, 2016 - 2019</p>';

    /** What the copy of the sample must not show. */
    private const array HIDDEN = ['98765', '43210', 'sample.candidate', 'example.com'];

    public function handle(ResumeMasker $masker, MaskedResumes $resumes): int
    {
        $programs = $masker->programs();

        $this->table(['Program', 'What it does', 'Installed', 'Version'], collect(self::PROGRAMS)->map(fn (array $program, string $key): array => [
            $program['label'],
            $program['use'],
            $programs[$key]['path'] ?? 'no',
            $programs[$key]['version'] ?? '—',
        ])->values()->all());

        $missing = collect(self::PROGRAMS)->filter(fn (array $program, string $key): bool => $programs[$key]['path'] === null);

        if ($missing->isNotEmpty()) {
            $this->line('To install what is missing, run as the server\'s administrator:');
            $this->line('  '.$this->installLine($missing));
        }

        if ($missing->contains('needed', true)) {
            $this->error('Interviewers cannot open resumes yet: they get a note instead until Ghostscript and Tesseract (English) are installed.');

            return self::FAILURE;
        }

        $started = microtime(true);
        $copy = $masker->maskContents(Pdf::loadHTML(self::SAMPLE)->output(), 'pdf');
        $seconds = microtime(true) - $started;
        $read = $copy === null ? null : $masker->readBack($copy);

        if ($read === null) {
            $this->error('The sample resume could not be masked: the programs are installed but failed (see the application log).');

            return self::FAILURE;
        }

        $stillShown = collect(self::HIDDEN)->filter(fn (string $text): bool => str_contains($read, $text));

        if ($stillShown->isNotEmpty()) {
            $this->error('The copy of the sample resume still shows '.$stillShown->implode(', ').'.');

            return self::FAILURE;
        }

        if (! str_contains($read, 'Sample Candidate')) {
            $this->error('The copy of the sample resume cannot be read: the candidate\'s name was not found in it.');

            return self::FAILURE;
        }

        $this->info(sprintf('Sample resume masked in %.1f seconds: the phone number and email are hidden, the rest is readable.', $seconds));

        match ($resumes->maker()) {
            'worker' => $this->line('Copies are made ahead by the queue worker of the documents queue, and open at once.'),
            'after-page' => $this->line('No queue worker serves the documents queue: copies are made right after the page that asks for one has been sent, so nobody waits for them.'),
            'sync' => $this->warn('The queue connection is sync: a copy is made while the page that asks for it waits. Use the database queue to make them ahead.'),
        };

        return self::SUCCESS;
    }

    /**
     * The command that installs the missing programs with this server's package manager.
     *
     * @param  Collection<string, array{label: string, use: string, needed: bool, apt: string, dnf: string}>  $missing
     */
    private function installLine(Collection $missing): string
    {
        $finder = new ExecutableFinder;

        return match (true) {
            $finder->find('apt-get') !== null => 'sudo apt-get update && sudo apt-get install -y '.$missing->pluck('apt')->implode(' '),
            $finder->find('dnf') !== null => 'sudo dnf install -y epel-release && sudo dnf install -y '.$missing->pluck('dnf')->implode(' '),
            default => 'install these packages: '.$missing->pluck('apt')->implode(' '),
        };
    }
}
