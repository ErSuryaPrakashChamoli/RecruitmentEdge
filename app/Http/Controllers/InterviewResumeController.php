<?php

namespace App\Http\Controllers;

use App\Filament\Resources\Interviews\Schemas\InterviewerBriefing;
use App\Models\AuditLog;
use App\Models\Interview;
use App\Models\Tenant;
use App\Models\User;
use App\Services\MaskedResumes;
use App\Services\ResumeMasker;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * The resume of an interview's candidate as its interviewer reads it (owner, 2026-12-22): a copy with the phone numbers and
 * email addresses blacked out (ResumeMasker), never the original, which the interviewer cannot open (PrivateFileController
 * serves it only to whoever may view the candidate). Like files.private, the link is signed, short-lived and bound to the
 * staff user and tenant it was issued to; the copy is for whoever may view the interview, and every open is audited.
 *
 * The copy is made ahead (MaskedResumes) and sent at once. In the few seconds before it is there, a short page says it is
 * being prepared and opens it by itself; the copy is never made while this request waits (except with the sync queue).
 */
class InterviewResumeController extends Controller
{
    /** While the copy is being made: the page asks again every few seconds, within the life of the link. */
    private const string PREPARING = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta http-equiv="refresh" content="3">'
        .'<title>Preparing the resume</title><style>body{font-family:system-ui,sans-serif;margin:3rem;color:#334155}</style></head>'
        .'<body><p>The resume, with its phone numbers and email hidden, is being prepared. It opens here by itself in a few seconds.</p></body></html>';

    private const array HEADERS = [
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        'X-Content-Type-Options' => 'nosniff',
    ];

    public static function url(Interview $interview): string
    {
        return URL::temporarySignedRoute('files.interview-resume', now()->addMinutes(PrivateFileController::URL_TTL_MINUTES), [
            'interview' => $interview->getKey(),
            'user' => (int) auth('web')->id(),
            'tenant' => TenantContext::current()->id(),
        ], absolute: false);
    }

    public function __invoke(Request $request, MaskedResumes $resumes, ResumeMasker $masker): Response
    {
        $user = $request->user('web');
        abort_unless($user instanceof User && (int) $request->query('user') === (int) $user->getKey(), 403);

        $tenant = Tenant::query()->find($request->query('tenant'));
        abort_unless($tenant instanceof Tenant && $user->canAccessTenant($tenant), 404);

        return TenantContext::current()->run($tenant, fn (): Response => $this->serve($request, $user, $resumes, $masker));
    }

    private function serve(Request $request, User $user, MaskedResumes $resumes, ResumeMasker $masker): Response
    {
        $interview = Interview::query()->find($request->query('interview'));
        abort_unless($interview instanceof Interview && $user->can('view', $interview), 404);

        $candidate = $interview->candidateApplication?->candidate;
        $path = InterviewerBriefing::resumePath($interview);
        abort_unless($candidate !== null && $path !== null && Storage::disk(PrivateFileController::DISK)->exists($path), 404);

        $resumes->prepare($candidate);
        $copy = $resumes->ready($candidate);

        if ($copy !== null) {
            AuditLog::record($interview, 'masked_resume_opened', null, ['path' => $path]);

            return Storage::disk(PrivateFileController::DISK)->response($copy, 'resume-contact-details-hidden.pdf', [
                'Content-Type' => 'application/pdf',
                ...self::HEADERS,
            ]);
        }

        if (! $resumes->hasFailed($candidate)) {
            return response(self::PREPARING, 202, [
                'Content-Type' => 'text/html; charset=UTF-8',
                ...self::HEADERS,
                // A sandboxed page may not refresh itself; this one holds nothing but the sentence above.
                'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'",
            ]);
        }

        return response($masker->isAvailable()
                ? 'The copy of this resume with its phone numbers and email hidden could not be made. Ask the recruiter about the resume.'
                : 'This server cannot hide the phone numbers and email in a resume yet (Ghostscript and Tesseract are not installed). Ask your administrator.', 503, [
                    'Content-Type' => 'text/plain; charset=UTF-8',
                    ...self::HEADERS,
                ]);
    }
}
