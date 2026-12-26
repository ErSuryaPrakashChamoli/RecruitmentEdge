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

        <x-portal.card title="Documents" description="PDF, Word, JPG or PNG, up to {{ intdiv($maxKilobytes, 1024) }} MB each.">
            @if ($missingDocuments !== [])
                <p class="mb-4 text-sm">Still needed: {{ implode(', ', $missingDocuments) }}</p>
            @endif

            <form method="POST" action="{{ route('portal.documents.store') }}" enctype="multipart/form-data" class="flex flex-col gap-4 sm:flex-row sm:items-end">
                @csrf
                <label class="flex flex-1 flex-col gap-1 text-sm font-medium">
                    Document type
                    <select name="document_type" required class="@include('portal.partials.input-class')">
                        @foreach ($types as $type)
                            <option value="{{ $type->value }}" @selected(old('document_type') === $type->value)>{{ $type->label() }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="flex flex-1 flex-col gap-1 text-sm font-medium">
                    File
                    <input type="file" name="file" required accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" class="@include('portal.partials.input-class')">
                </label>
                <button type="submit" class="rounded-lg border border-line px-4 py-2 text-sm font-semibold hover:bg-surface-muted">Upload</button>
            </form>

            @foreach ($documents as $document)
                <div class="mt-3 flex items-center justify-between gap-3 border-t border-line pt-3 text-sm">
                    <span>{{ $document->document_type->label() }}</span>
                    <span class="text-ink-muted">{{ $document->status->label() }} · {{ $document->created_at->format('d M Y') }}</span>
                </div>
            @endforeach
        </x-portal.card>

        <form method="POST" action="{{ route('portal.preboarding.submit') }}" class="flex flex-wrap items-center gap-3">
            @csrf
            <button type="submit" @disabled(! $complete) class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-brand-ink hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50">Submit to HR</button>
            <p class="text-xs text-ink-muted">{{ $complete ? 'After this you cannot change them yourself.' : 'You can submit once nothing above is still needed.' }}</p>
        </form>
    @endif
</x-portal.layout>
