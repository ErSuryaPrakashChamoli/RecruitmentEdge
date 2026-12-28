<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\AuditLog;
use App\Models\CandidateDocument;
use App\Models\User;
use App\Services\Lifecycle\RowLock;
use App\Services\Tenancy\TenantStorage;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Files a candidate's upload under what it really is (owner, 2026-12-28): candidates sent all their papers as "Resume",
 * often in one PDF, and the recruiter could not find out which were there.
 *
 * - One type and no pages: the document only changes its type.
 * - Several types, or pages of a PDF: a document is made for each, with its own copy of the file, cut down to its pages
 *   where Ghostscript is installed. The upload stays as the original ("Other", `sorted_at`), which nobody has to verify.
 *
 * Whatever was verified before is checked again. JoiningVerificationService hears of each through the model.
 */
class DocumentSorting
{
    private const string DISK = 'local';

    private const int MOST_PARTS = 15;

    public function __construct(private readonly PdfPages $pages) {}

    /**
     * Whether a document may be sorted by this person: not one already verified as what it is or refused, nor an original
     * again. A verified "Resume" or "Other" may: it may hold more than that.
     */
    public static function maySort(User $actor, CandidateDocument $document): bool
    {
        return $document->sorted_at === null && filled($document->file_path)
            && (in_array($document->status, [null, DocumentStatus::Pending, DocumentStatus::Submitted], true)
                || ($document->status === DocumentStatus::Verified && $document->document_type->isCatchAll()))
            && $actor->can('update', $document);
    }

    /**
     * @param  list<array{document_type?: DocumentType|string|null, from?: int|string|null, to?: int|string|null}>  $parts  what the file holds, each with its pages if only some
     * @return Collection<int, CandidateDocument> the documents it was sorted into
     *
     * @throws DomainException when the actor may not, or the parts make no sense
     */
    public function sort(CandidateDocument $document, User $actor, array $parts): Collection
    {
        $parts = $this->clean($document, $parts);
        $written = [];

        try {
            return DB::transaction(function () use ($document, $actor, $parts, &$written): Collection {
                RowLock::fresh($document);

                if (! self::maySort($actor, $document)) {
                    throw new DomainException('This document cannot be sorted: it is already checked or sorted, or it is not yours to change.');
                }

                $sentAs = $document->document_type;

                if (count($parts) === 1 && $parts[0]['from'] === null) {
                    $document->update(['document_type' => $parts[0]['type'], 'status' => DocumentStatus::Submitted, 'verified_by' => null, 'verified_at' => null]);
                    $sorted = new Collection([$document]);
                } else {
                    $sorted = new Collection;

                    foreach ($parts as $part) {
                        $sorted->push($this->part($document, $part, $written));
                    }

                    $document->update(['document_type' => DocumentType::Other, 'sorted_at' => now()]);
                }

                AuditLog::record($document, 'document_sorted', ['document_type' => $sentAs->value], ['document_types' => array_map(fn (array $part): string => $part['type']->value, $parts)]);

                return $sorted;
            });
        } catch (Throwable $e) {
            Storage::disk(self::DISK)->delete($written);

            throw $e;
        }
    }

    /**
     * @param  array{type: DocumentType, from: int|null, to: int|null}  $part
     * @param  list<string>  $written
     */
    private function part(CandidateDocument $document, array $part, array &$written): CandidateDocument
    {
        $disk = Storage::disk(self::DISK);
        $extension = strtolower(pathinfo($document->file_path, PATHINFO_EXTENSION));
        $path = TenantStorage::path("candidate-documents/{$document->candidate_id}").'/'.Str::random(40).($extension !== '' ? ".{$extension}" : '');
        $written[] = $path;

        $isCut = $part['from'] !== null && $this->pages->extract($document->file_path, $part['from'], $part['to'], $path);

        if ($part['from'] !== null && ! $isCut && PdfPages::ghostscript() !== null) {
            throw new DomainException("Pages {$part['from']} to {$part['to']} could not be read from this file. Check the page numbers, or leave them empty to keep the whole file.");
        }

        if (! $isCut && ! ($disk->exists($document->file_path) && $disk->copy($document->file_path, $path))) {
            throw new DomainException('The file is no longer there. Ask the candidate for a new copy.');
        }

        $pages = match (true) {
            $part['from'] === null => 'the whole file',
            $part['from'] === $part['to'] => "page {$part['from']}",
            default => "pages {$part['from']} to {$part['to']}",
        };

        return CandidateDocument::query()->create([
            'candidate_id' => $document->candidate_id,
            'candidate_joining_id' => $document->candidate_joining_id,
            'document_type' => $part['type'],
            'file_path' => $path,
            'original_name' => $document->original_name,
            'status' => DocumentStatus::Submitted,
            'remarks' => "Sorted from the file sent as {$document->document_type->label()}: {$pages}.",
        ]);
    }

    /**
     * @param  list<array{document_type?: DocumentType|string|null, from?: int|string|null, to?: int|string|null}>  $parts
     * @return list<array{type: DocumentType, from: int|null, to: int|null}>
     */
    private function clean(CandidateDocument $document, array $parts): array
    {
        $isPdf = strtolower(pathinfo((string) $document->file_path, PATHINFO_EXTENSION)) === 'pdf';

        $clean = array_values(array_map(function (array $part) use ($isPdf): array {
            $type = $part['document_type'] ?? null;
            $type = $type instanceof DocumentType ? $type : DocumentType::tryFrom((string) $type);
            $from = filled($part['from'] ?? null) ? (int) $part['from'] : null;
            $to = filled($part['to'] ?? null) ? (int) $part['to'] : $from;
            $from ??= $to !== null ? 1 : null;

            if ($type === null) {
                throw new DomainException('Say what each document is.');
            }

            if ($from !== null && ! $isPdf) {
                throw new DomainException('Pages can be given for a PDF only.');
            }

            if ($from !== null && ($from < 1 || $to < $from)) {
                throw new DomainException('The last page cannot come before the first.');
            }

            return ['type' => $type, 'from' => $from, 'to' => $to];
        }, $parts));

        if ($clean === [] || count($clean) > self::MOST_PARTS) {
            throw new DomainException($clean === [] ? 'Say which documents this file holds.' : 'Sort a file into at most '.self::MOST_PARTS.' documents.');
        }

        return $clean;
    }
}
