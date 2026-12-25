{{--
    The papers that show what a candidate earns now, on the request to approve their salary (owner, 2026-12-25), each with a
    link that opens it. $documents: Collection of App\Models\CandidateDocument, the latest first; $timezone: string.
--}}
@php
    use App\Filament\Actions\OpenFileAction;
@endphp

<ul class="space-y-2">
    @foreach ($documents as $document)
        <li class="flex flex-wrap items-center gap-2">
            <a href="{{ OpenFileAction::url($document->file_path) }}" target="_blank" rel="noopener" class="re-chip-link"><x-filament::icon icon="heroicon-m-document-text" class="size-4" />{{ $document->document_type->label() }}</a>
            <span class="re-work-soft">
                {{ collect([
                    'Added '.$document->created_at->setTimezone($timezone)->format('j M Y'),
                    $document->status?->label(),
                    $document->remarks,
                ])->filter()->implode(' · ') }}
            </span>
        </li>
    @endforeach
</ul>
