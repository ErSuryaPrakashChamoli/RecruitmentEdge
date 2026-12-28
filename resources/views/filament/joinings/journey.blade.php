@php
    $steps = app(\App\Services\JoiningSteps::class);
    $next = $steps->nextFor($joining);
@endphp

{{-- Every step from the preboarding link to the finished onboarding, and what comes now (JoiningSteps). --}}
<div class="space-y-4">
    <ol class="flex flex-wrap items-center gap-2">
        @foreach ($steps->journey($joining) as $item)
            <li class="flex items-center gap-2">
                <x-filament::badge
                    :color="match ($item['state']) { 'done' => 'success', 'now' => 'warning', default => 'gray' }"
                    :icon="$item['state'] === 'done' ? 'heroicon-m-check' : null"
                >
                    <span class="sr-only">{{ match ($item['state']) { 'done' => 'Done:', 'now' => 'Now:', default => 'Later:' } }}</span>
                    {{ $item['step']->done() }}
                </x-filament::badge>
                @if (! $loop->last)
                    <x-filament::icon icon="heroicon-o-arrow-right" class="h-3.5 w-3.5 text-gray-300 dark:text-gray-600" />
                @endif
            </li>
        @endforeach
    </ol>

    @if ($next !== null)
        <div>
            <p class="text-sm font-medium text-gray-950 dark:text-white">{{ $next === \App\Enums\JoiningStep::Closed ? $next->heading() : 'Next: '.lcfirst($next->heading()) }}</p>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $steps->explain($joining, $next) }}</p>
        </div>
    @else
        <p class="text-sm font-medium text-gray-950 dark:text-white">Every step is done.</p>
    @endif
</div>
