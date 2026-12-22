<?php

use App\Services\ResumeMasker;
use App\Services\WorkerHeartbeat;
use Mockery\MockInterface;

/**
 * ops:resume-masking says whether this server can make the interviewer's copy of a resume: which programs are missing,
 * the line that installs them, whether a sample resume comes out with its phone number and email hidden, and who makes the
 * copies ahead.
 */

/**
 * Every program found, and the copy of the sample read back as $readBack.
 */
function resumeMaskingStandIn(string $readBack): void
{
    test()->mock(ResumeMasker::class, function (MockInterface $masker) use ($readBack): void {
        $masker->shouldReceive('programs')->andReturn(array_fill_keys(['ghostscript', 'tesseract', 'pdftotext', 'libreoffice'], ['path' => '/usr/bin/program', 'version' => '1']));
        $masker->shouldReceive('maskContents')->andReturn('%PDF-1.4');
        $masker->shouldReceive('readBack')->andReturn($readBack);
    });
}

test('with the programs installed it masks a sample resume and reads it back', function (): void {
    $this->artisan('ops:resume-masking')
        ->expectsOutputToContain('the phone number and email are hidden, the rest is readable')
        ->assertSuccessful();
})->skip(fn (): bool => ! app(ResumeMasker::class)->isAvailable(), 'Ghostscript and Tesseract are not installed.');

test('without Tesseract it fails and gives the line that installs it', function (): void {
    config(['services.resume_masking.tesseract' => '/nowhere/tesseract']);

    $this->artisan('ops:resume-masking')
        ->expectsOutputToContain('tesseract')
        ->expectsOutputToContain('Interviewers cannot open resumes yet')
        ->assertFailed();
});

test('it fails when the copy of the sample still shows the phone number', function (): void {
    resumeMaskingStandIn('Sample Candidate Phone: +91 98765 43210');

    $this->artisan('ops:resume-masking')
        ->expectsOutputToContain('still shows 98765, 43210')
        ->assertFailed();
});

test('it says who makes the copies ahead on this server', function (string $connection, bool $workerHeard, string $line): void {
    config(['queue.default' => $connection]);

    if ($workerHeard) {
        app(WorkerHeartbeat::class)->beat(collect(config('queue.workers'))->first(fn (string $queues): bool => str_contains($queues, 'documents')));
    }

    resumeMaskingStandIn('Sample Candidate Example Travels 2016 - 2019');

    $this->artisan('ops:resume-masking')->expectsOutputToContain($line)->assertSuccessful();
})->with([
    'the queue worker' => ['database', true, 'made ahead by the queue worker of the documents queue'],
    'no queue worker' => ['database', false, 'copies are made right after the page that asks for one has been sent'],
    'the sync queue' => ['sync', false, 'a copy is made while the page that asks for it waits'],
]);
