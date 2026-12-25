<?php

namespace App\Filament\Resources\Offers\Schemas;

use App\Enums\DocumentType;
use App\Models\Candidate;
use App\Models\CandidateDocument;
use App\Services\SalaryApprovals\SalaryProofs;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;

/**
 * The papers that show what the candidate earns now, sent with the salary (owner, 2026-12-25): on the new offer and in
 * "Send salary for approval". Required while a candidate who has worked before has none (SalaryProofs). The files stay
 * unsaved until the salary is sent (OfferService::sendForApproval()), so one that is refused can simply be sent again.
 */
final class SalaryProofFields
{
    public const string FIELD = 'salary_proofs';

    public const string REQUIRED = 'This candidate has worked before: add a salary slip, a bank statement, the offer letter of their last employer or another proof of pay.';

    public static function make(): Repeater
    {
        $candidate = fn (Get $get, ?Model $record): ?Candidate => OfferCompensationFields::application($get, $record)?->candidate;
        $isRequired = fn (Get $get, ?Model $record): bool => ($found = $candidate($get, $record)) !== null && SalaryProofs::areMissingFor($found);

        return Repeater::make(self::FIELD)
            ->label('Supporting documents for the salary')
            ->helperText(fn (Get $get, ?Model $record): string => self::help($candidate($get, $record)))
            ->schema([
                Select::make('document_type')
                    ->label('What it is')
                    ->options(collect(DocumentType::payProofs())->mapWithKeys(fn (DocumentType $type): array => [$type->value => $type->label()])->all())
                    ->default(DocumentType::SalarySlip->value)
                    ->required(),
                FileUpload::make('file')
                    ->label('File')
                    ->storeFiles(false)
                    ->acceptedFileTypes(CandidateDocument::STAFF_UPLOAD_MIME_TYPES)
                    ->maxSize(CandidateDocument::STAFF_UPLOAD_MAX_KB)
                    ->required(),
            ])
            ->columns(['default' => 1, 'md' => 2])
            ->defaultItems(0)
            ->addActionLabel('Add a document')
            ->required($isRequired)
            ->validationMessages(['required' => self::REQUIRED]);
    }

    /**
     * What the approvers' papers come to, for whoever sends the salary.
     */
    private static function help(?Candidate $candidate): string
    {
        $kinds = 'PDF, Word, JPEG or PNG, up to '.(CandidateDocument::STAFF_UPLOAD_MAX_KB / 1024).' MB each. The approvers open them with the salary.';

        if ($candidate === null) {
            return 'A salary slip, a bank statement or the offer letter of the last employer. '.$kinds;
        }

        $onFile = SalaryProofs::of($candidate);

        return match (true) {
            $onFile->isNotEmpty() => 'Already with the candidate: '.$onFile->map(fn (CandidateDocument $document): string => $document->document_type->label())->unique()->implode(', ').'. Add more if you have them. '.$kinds,
            SalaryProofs::areNeededFor($candidate) => 'Required: the candidate has worked before. Add at least one paper that shows what they earn now: a salary slip, a bank statement or the offer letter of their last employer. '.$kinds,
            default => 'The candidate is a fresher, so none is needed. Add any that help the approvers. '.$kinds,
        };
    }

    /**
     * The papers in a form's data.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public static function in(array $data): array
    {
        return array_values((array) ($data[self::FIELD] ?? []));
    }
}
