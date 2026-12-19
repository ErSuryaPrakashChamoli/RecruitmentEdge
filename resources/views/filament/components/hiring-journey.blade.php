{{-- The hiring journey in the top bar: the steps from requisition to joining, with the current one marked. --}}
@php
    $steps = \App\Filament\Support\PageGuide::journeyFor(\Livewire\Livewire::isLivewireRequest() ? (string) \Livewire\Livewire::originalPath() : request()->path());
@endphp

@if (count($steps) > 1)
    <nav class="re-journey" aria-label="Hiring journey">
        @foreach ($steps as $step)
            @if (! $loop->first)
                <span class="re-journey-link" aria-hidden="true"></span>
            @endif
            <a href="{{ $step['url'] }}" class="re-journey-step" title="{{ $step['purpose'] }}" @if ($step['current']) aria-current="step" @endif>
                <span class="re-journey-number" aria-hidden="true">{{ $step['number'] }}</span>
                {{ $step['label'] }}
            </a>
        @endforeach
    </nav>
@endif
