<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * "Download all" of a candidate's documents (owner, 2026-12-30): one ZIP with a folder for each kind. Like files.private,
 * the link is signed, short-lived and bound to the staff user and tenant it was issued to. Only the documents that person
 * may open are in it, and each is audited as if it had been opened by itself. A file that was sorted into its documents is
 * left out, as those are in it.
 */
class CandidateDocumentsZipController extends Controller
{
    public static function url(Candidate $candidate): string
    {
        return URL::temporarySignedRoute('files.candidate-documents', now()->addMinutes(PrivateFileController::URL_TTL_MINUTES), [
            'candidate' => $candidate->getKey(),
            'user' => (int) auth('web')->id(),
            'tenant' => TenantContext::current()->id(),
        ], absolute: false);
    }

    /**
     * The documents of the candidate with a file that this person may open, in the order they are reviewed.
     *
     * @return Collection<int, CandidateDocument>
     */
    public static function documentsFor(User $user, Candidate $candidate): Collection
    {
        return CandidateDocument::query()->where('candidate_id', $candidate->getKey())->whereNotNull('file_path')->whereNull('sorted_at')
            ->orderBy('id')->get()->toBase()
            ->filter(fn (CandidateDocument $document): bool => $user->can('view', $document))
            ->values();
    }

    public function __invoke(Request $request): BinaryFileResponse
    {
        $user = $request->user('web');
        abort_unless($user instanceof User && (int) $request->query('user') === (int) $user->getKey(), 403);

        $tenant = Tenant::query()->find($request->query('tenant'));
        abort_unless($tenant instanceof Tenant && $user->canAccessTenant($tenant), 404);

        return TenantContext::current()->run($tenant, fn (): BinaryFileResponse => $this->serve($request, $user));
    }

    private function serve(Request $request, User $user): BinaryFileResponse
    {
        $candidate = Candidate::query()->withTrashed()->find($request->query('candidate'));
        abort_unless($candidate instanceof Candidate, 404);

        $disk = Storage::disk(PrivateFileController::DISK);
        $documents = self::documentsFor($user, $candidate)->filter(fn (CandidateDocument $document): bool => $disk->exists($document->file_path));
        abort_if($documents->isEmpty(), 404);

        $path = (string) tempnam(sys_get_temp_dir(), 'candidate-documents-');
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The documents could not be put together.');
        }

        $counts = [];

        foreach ($documents as $document) {
            $name = $document->document_type->category()->label().'/'.$document->document_type->label();
            $counts[$name] = ($counts[$name] ?? 0) + 1;
            $extension = strtolower(pathinfo($document->file_path, PATHINFO_EXTENSION));
            $zip->addFile($disk->path($document->file_path), $name.($counts[$name] > 1 ? " {$counts[$name]}" : '').($extension !== '' ? ".{$extension}" : ''));
        }

        if ($zip->close() !== true) {
            @unlink($path);

            throw new RuntimeException('The documents could not be put together.');
        }

        foreach ($documents as $document) {
            AuditLog::record($document, 'private_file_downloaded', null, ['path' => $document->file_path, 'in' => 'all documents']);
        }

        return response()->download($path, CandidateDocument::fileNameFor($candidate, 'documents', 'zip'), [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend();
    }
}
