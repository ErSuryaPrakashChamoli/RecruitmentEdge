<?php

use App\Enums\CandidateStage;
use App\Enums\InterviewStatus;
use App\Events\InterviewScheduled;
use App\Filament\Resources\Interviews\Pages\ViewInterview;
use App\Http\Controllers\InterviewResumeController;
use App\Jobs\PrepareMaskedResumeJob;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\Interview;
use App\Models\Interviewer;
use App\Models\Tenant;
use App\Models\User;
use App\Services\MaskedResumes;
use App\Services\ResumeMasker;
use App\Services\Tenancy\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery\MockInterface;

use function Pest\Laravel\actingAs;

/**
 * The interviewer reads the candidate's resume as a copy with the phone numbers and email addresses blacked out, never the
 * original (owner, 2026-12-22). The copy is made ahead, so that it opens at once (MaskedResumes), by Ghostscript and
 * Tesseract; the tests that make a real one need them installed, the others stand in for ResumeMasker.
 */
beforeEach(function (): void {
    $this->seed(RolePermissionSeeder::class);
    $this->recruiter = staffMember('recruiter', staffMember('manager'));
    $this->interviewer = staffMember('employee');
    Interviewer::factory()->create(['employee_id' => $this->interviewer->employee_id]);
    $this->resume = "tenants/{$this->tenant->id}/resumes/asha-verma.pdf";
    $this->candidate = Candidate::factory()->create(['created_by' => $this->recruiter->employee_id, 'resume_path' => $this->resume]);
    $this->interview = Interview::factory()->create([
        'candidate_application_id' => CandidateApplication::factory()->create([
            'candidate_id' => $this->candidate->id,
            'recruiter_id' => $this->recruiter->employee_id,
            'current_stage' => CandidateStage::Interview1,
        ])->id,
        'interviewer_id' => $this->interviewer->employee_id,
        'scheduled_at' => now()->addHour(),
        'status' => InterviewStatus::Confirmed,
    ]);
    Storage::disk('local')->put($this->resume, Pdf::loadHTML(
        '<h1>Asha Verma</h1><p>Phone: +91 98765 43210</p><p>Email: asha.verma@example.com</p><p>Example Travels, 2016 - 2019</p>',
    )->output());
});

/**
 * What Tesseract reads in a PDF, and what text the PDF itself holds.
 *
 * @return array{read: string, text: string}
 */
function resumeCopyContents(string $pdf): array
{
    $folder = sys_get_temp_dir().'/resume-copy-'.Str::uuid();
    mkdir($folder);
    file_put_contents("{$folder}/copy.pdf", $pdf);

    Process::run(['gs', '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sDEVICE=png16m', '-r200', "-sOutputFile={$folder}/page.png", "{$folder}/copy.pdf"])->throw();
    $read = Process::run(['tesseract', "{$folder}/page.png", '-'])->throw()->output();
    $text = Process::run(['pdftotext', "{$folder}/copy.pdf", '-'])->output();

    array_map(unlink(...), glob("{$folder}/*") ?: []);
    rmdir($folder);

    return ['read' => $read, 'text' => $text];
}

test('the interviewer opens the resume with its phone number and email blacked out, and nothing else of the file', function (): void {
    actingAs($this->interviewer);

    $response = $this->get(InterviewResumeController::url($this->interview))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
    $copy = resumeCopyContents((string) $response->streamedContent());

    expect($copy['read'])->toContain('Asha Verma', 'Example Travels', '2016')
        ->not->toContain('98765')->not->toContain('43210')->not->toContain('asha.verma')->not->toContain('example.com')
        ->and(preg_replace('/\s+/', '', $copy['text']))->toBe('')
        ->and(AuditLog::query()->where('action', 'masked_resume_opened')->pluck('auditable_id')->all())->toBe([$this->interview->id]);
})->skip(fn (): bool => ! app(ResumeMasker::class)->isAvailable(), 'Ghostscript and Tesseract are not installed.');

test('the interview\'s page opens the copy for the interviewer and the original for the recruiter', function (User $reader, string $route): void {
    actingAs($reader);

    $component = Livewire::test(ViewInterview::class, ['record' => $this->interview->getRouteKey()])
        ->callAction(TestAction::make('openResume'));

    expect(collect($component->effects['xjs'] ?? [])->pluck('expression')->implode(' '))->toContain("window.open('\\/files\\/{$route}?");
})->with([
    'the interviewer' => [fn (): User => $this->interviewer, 'interview-resume'],
    'the recruiter' => [fn (): User => $this->recruiter, 'private'],
]);

test('the copy is only for whoever may open the interview, with a link issued to them in its own tenant', function (): void {
    actingAs($this->interviewer);
    $link = InterviewResumeController::url($this->interview);
    $foreignTenant = TenantContext::current()->run(Tenant::factory()->create(), fn (): string => InterviewResumeController::url($this->interview));

    $this->get($foreignTenant)->assertNotFound();

    actingAs($someoneElse = staffMember('employee'));
    Interviewer::factory()->create(['employee_id' => $someoneElse->employee_id]);
    $this->get($link)->assertForbidden();
    $this->get(InterviewResumeController::url($this->interview))->assertNotFound();

    expect(AuditLog::query()->where('action', 'masked_resume_opened')->count())->toBe(0);
});

test('when the copy cannot be made the interviewer gets a note, never the original', function (string $tesseract, string $content, string $note): void {
    config(['services.resume_masking.tesseract' => $tesseract]);

    if ($tesseract === 'tesseract' && ! app(ResumeMasker::class)->isAvailable()) {
        $this->markTestSkipped('Ghostscript and Tesseract are not installed.');
    }

    Storage::disk('local')->put($this->resume, $content);
    actingAs($this->interviewer);

    $this->get(InterviewResumeController::url($this->interview))
        ->assertStatus(503)
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertSee($note)
        ->assertDontSee($content);

    expect(AuditLog::query()->where('action', 'masked_resume_opened')->count())->toBe(0);
})->with([
    'Tesseract is not installed' => ['/nowhere/tesseract', '%PDF-1.4 Asha Verma 9876543210', 'Ghostscript and Tesseract are not installed'],
    'the file is neither a PDF nor a Word document' => ['tesseract', 'Asha Verma 9876543210', 'could not be made'],
]);

describe('the copy is made ahead', function (): void {
    test('a copy made before is sent at once, without being made again', function (): void {
        Storage::disk('local')->put(MaskedResumes::copyPath($this->resume), '%PDF-1.4 the copy');
        $this->mock(ResumeMasker::class, fn (MockInterface $masker) => $masker->shouldNotReceive('mask'));
        actingAs($this->interviewer);

        $response = $this->get(InterviewResumeController::url($this->interview))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        expect($response->streamedContent())->toBe('%PDF-1.4 the copy');
    });

    test('booking an interview, and the interviewer opening its page, have the copy made', function (): void {
        Queue::fake();

        event(new InterviewScheduled($this->interview));
        Queue::assertPushed(PrepareMaskedResumeJob::class, fn (PrepareMaskedResumeJob $job): bool => $job->candidateId === $this->candidate->id);

        Queue::fake();
        actingAs($this->recruiter);
        Livewire::test(ViewInterview::class, ['record' => $this->interview->getRouteKey()]);
        Queue::assertNothingPushed();

        actingAs($this->interviewer);
        Livewire::test(ViewInterview::class, ['record' => $this->interview->getRouteKey()]);
        Queue::assertPushed(PrepareMaskedResumeJob::class);
    });

    test('a new resume replaces the copy of the old one', function (): void {
        Storage::disk('local')->put($old = MaskedResumes::copyPath($this->resume), '%PDF-1.4 the old copy');
        Storage::disk('local')->put($newResume = "tenants/{$this->tenant->id}/resumes/asha-verma-2.pdf", '%PDF-1.4 the new resume');
        Queue::fake();

        $this->candidate->update(['resume_path' => $newResume]);

        expect(Storage::disk('local')->exists($old))->toBeFalse();
        Queue::assertPushed(PrepareMaskedResumeJob::class, fn (PrepareMaskedResumeJob $job): bool => $job->candidateId === $this->candidate->id);
    });

    test('while the copy is being made the interviewer gets a page that opens it by itself', function (): void {
        Queue::fake();
        actingAs($this->interviewer);

        $this->get(InterviewResumeController::url($this->interview))
            ->assertStatus(202)
            ->assertSee('is being prepared')
            ->assertSee('<meta http-equiv="refresh" content="3">', escape: false)
            ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'");

        expect(AuditLog::query()->where('action', 'masked_resume_opened')->count())->toBe(0);
    });

    test('without a queue worker the copy is made right after the page is sent', function (): void {
        config(['queue.default' => 'database']);
        $this->mock(ResumeMasker::class, fn (MockInterface $masker) => $masker->shouldReceive('mask')->once()->andReturn('%PDF-1.4 the copy'));
        actingAs($this->interviewer);

        $this->get(InterviewResumeController::url($this->interview))->assertStatus(202);
        $second = $this->get(InterviewResumeController::url($this->interview))->assertOk();

        expect($second->streamedContent())->toBe('%PDF-1.4 the copy')
            ->and(DB::table('jobs')->count())->toBe(0);
    });

    test('a resume whose copy could not be made is not read again on every click', function (): void {
        $this->mock(ResumeMasker::class, function (MockInterface $masker): void {
            $masker->shouldReceive('mask')->once()->andReturnNull();
            $masker->shouldReceive('isAvailable')->andReturnTrue();
        });
        actingAs($this->interviewer);

        $this->get(InterviewResumeController::url($this->interview))->assertStatus(503);
        $this->get(InterviewResumeController::url($this->interview))->assertStatus(503)->assertSee('could not be made');
    });

    test('a copy that could not be made is tried again ten minutes later by the app\'s clock, not the file\'s', function (): void {
        $this->travel(1)->days();
        $this->mock(ResumeMasker::class, function (MockInterface $masker): void {
            $masker->shouldReceive('mask')->twice()->andReturnNull();
            $masker->shouldReceive('isAvailable')->andReturnTrue();
        });
        actingAs($this->interviewer);

        $this->get(InterviewResumeController::url($this->interview))->assertStatus(503);
        $this->travel(9)->minutes();
        $this->get(InterviewResumeController::url($this->interview))->assertStatus(503);
        $this->travel(2)->minutes();
        $this->get(InterviewResumeController::url($this->interview))->assertStatus(503);
    });

    test('a copy being made is not started a second time, unless it has taken over three minutes by the app\'s clock', function (): void {
        $this->travel(1)->days();
        $tries = 0;
        $this->mock(ResumeMasker::class, function (MockInterface $masker) use (&$tries): void {
            $masker->shouldReceive('mask')->andReturnUsing(function () use (&$tries): string {
                if (++$tries === 1) {
                    app(MaskedResumes::class)->prepare($this->candidate);
                    expect($tries)->toBe(1);

                    $this->travel(4)->minutes();
                    app(MaskedResumes::class)->prepare($this->candidate);
                    expect($tries)->toBe(2);
                }

                return '%PDF-1.4 the copy';
            });
        });

        app(MaskedResumes::class)->make($this->candidate);

        expect($tries)->toBe(2);
    });
});
