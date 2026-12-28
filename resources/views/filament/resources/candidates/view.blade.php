<x-filament-panels::page>
    @php
        $record = $this->getRecord();
        $applicationIds = $this->applicationIds();
        $applicationCount = $this->applicationCount();
    @endphp

    <div class="re-person">
        <div class="re-person-head">
            @if (($photo = $record->informationSheets->first()?->photo_path) !== null)
                <img src="{{ \App\Filament\Actions\OpenFileAction::url($photo) }}" alt="Photo of {{ $record->full_name }}" class="re-person-photo">
            @else
                <x-recruitment.avatar-initials :name="$record->full_name" size="md" />
            @endif
            <p class="re-person-meta">{{ $record->candidate_code }} &middot; Source: {{ $record->source?->name ?? '—' }}</p>
            <livewire:candidate-contact :candidate-id="$record->id" :chips="true" :key="'contact-'.$record->id" />
        </div>

        @if (($facts = $this->facts()) !== [])
            <dl class="re-person-facts">
                @foreach ($facts as $label => $value)
                    <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                @endforeach
            </dl>
        @endif
    </div>

    @forelse ($applicationIds as $applicationId)
        <livewire:application-workspace :application-id="$applicationId" :key="'application-'.$applicationId" />
    @empty
        <div class="re-work re-work-empty">
            <p class="re-work-title">Not applied to any position yet</p>
            <p class="re-work-meta">Use “Apply to a position” above to start. The stages, interviews, offer and joining then appear here.</p>
        </div>
    @endforelse

    @if ($applicationCount > count($applicationIds))
        <p class="re-work-meta">{{ $applicationCount - count($applicationIds) }} older {{ \Illuminate\Support\Str::plural('application', $applicationCount - count($applicationIds)) }} in the Applications tab below.</p>
    @endif

    {{ $this->content }}

    <x-filament::section heading="Timeline" description="Every event across all applications, talent pools, referrals and the candidate portal, most recent first" collapsible>
        <x-recruitment.timeline :events="$this->getTimeline()" />
    </x-filament::section>
</x-filament-panels::page>
