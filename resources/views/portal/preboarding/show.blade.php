<x-portal.layout title="Your joining details">
    <div>
        <h1 class="text-2xl font-semibold">Your joining details</h1>
        <p class="text-sm text-ink-muted">
            @if ($submittedAt !== null)
                Submitted on {{ $submittedAt->format('d M Y') }}. Ask your recruiter if something has to change.
            @elseif ($open)
                The HR team needs these{{ $joining?->isToCome() ? ' before you join' : '' }}{{ $joining?->isToCome() && $joining->expected_doj ? ' on '.$joining->expected_doj->format('d M Y') : '' }}. Save as you go and come back any time.
            @else
                There is nothing to fill in any more.
            @endif
        </p>
    </div>

    @if ($open)
        @if ($corrections !== [])
            <x-portal.card title="Please correct" description="Your recruiter asks you to put this right, then to submit again.">
                <ul class="flex flex-col gap-3 text-sm font-medium">
                    @foreach ($corrections as $correction)
                        <li>{{ $correction }}</li>
                    @endforeach
                </ul>
            </x-portal.card>
        @endif

        <x-portal.card title="Details">
            <ul>
                @foreach ($pages as $page => $state)
                    <li class="flex flex-wrap items-center justify-between gap-3 border-b border-line py-3 last:border-b-0">
                        <div>
                            <p class="font-medium">{{ $state['label'] }}</p>
                            <p class="text-xs text-ink-muted">
                                @if ($state['missing'] !== [])
                                    Still needed: {{ implode(', ', $state['missing']) }}
                                @else
                                    {{ $state['required'] ? 'Complete' : 'Optional' }}
                                @endif
                            </p>
                        </div>
                        <a href="{{ route('portal.preboarding.edit', $page) }}" class="rounded-lg border border-line px-4 py-2 text-sm font-semibold hover:bg-surface-muted">{{ $state['missing'] !== [] ? 'Fill in' : 'Edit' }}<span class="sr-only"> {{ $state['label'] }}</span></a>
                    </li>
                @endforeach
            </ul>
        </x-portal.card>

        <x-portal.card title="Documents" description="Upload each document in its own place, not all of them in one file. PDF, Word, JPG or PNG, up to {{ intdiv($maxKilobytes, 1024) }} MB each.">
            @if ($missingDocuments !== [])
                <p class="mb-4 text-sm">Still needed: {{ implode(', ', $missingDocuments) }}</p>
            @endif

            <ul>
                @foreach ($places as $place)
                    <li class="flex flex-col gap-3 border-b border-line py-3 last:border-b-0">
                        <div>
                            <p class="font-medium">{{ $place['label'] }}</p>
                            <p class="text-xs text-ink-muted">{{ match (true) { $place['again'] => 'Upload a new copy', $place['given'] => 'Received', $place['needed'] => 'Needed', default => 'Optional' } }} · {{ $place['help'] }}</p>
                            @foreach ($documents->whereIn('document_type', $place['types']) as $document)
                                <p class="mt-1 text-sm">{{ $document->original_name ?? $document->document_type->label() }} <span class="text-ink-muted">· {{ $document->status->label() }} · {{ $document->created_at->format('d M Y') }}</span></p>
                            @endforeach
                        </div>
                        <form method="POST" action="{{ route('portal.documents.store') }}" enctype="multipart/form-data" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                            @csrf
                            <input type="hidden" name="document_type" value="{{ $place['type']->value }}">
                            <label class="flex flex-1 flex-col gap-1 text-sm font-medium">
                                <span class="sr-only">{{ $place['label'] }}: choose up to {{ \App\Http\Requests\Portal\UploadDocumentRequest::MAX_FILES }} files</span>
                                <input type="file" name="files[]" multiple required accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" class="@include('portal.partials.input-class')">
                            </label>
                            <button type="submit" class="rounded-lg border border-line px-4 py-2 text-sm font-semibold hover:bg-surface-muted">Upload<span class="sr-only"> {{ $place['label'] }}</span></button>
                        </form>
                    </li>
                @endforeach
            </ul>
        </x-portal.card>

        <form method="POST" action="{{ route('portal.preboarding.submit') }}" class="flex flex-wrap items-center gap-3">
            @csrf
            <button type="submit" @disabled(! $complete) class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-brand-ink hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50">Submit to HR</button>
            <p class="text-xs text-ink-muted">{{ $complete ? 'Everything is in. Press Submit to HR to finish; after this you cannot change it yourself.' : 'You can submit once nothing above is still needed.' }}</p>
        </form>
    @endif
</x-portal.layout>
