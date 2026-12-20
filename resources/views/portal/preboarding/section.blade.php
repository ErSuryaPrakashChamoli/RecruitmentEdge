@php
    use App\Services\OnboardingSections;

    $title = implode(' and ', array_map(fn (string $section): string => $section === $sections[0] ? OnboardingSections::labels()[$section] : lcfirst(OnboardingSections::labels()[$section]), $sections));
@endphp

<x-portal.layout :title="$title">
    <div>
        <p class="text-xs text-ink-muted"><a href="{{ route('portal.preboarding.show') }}" class="underline">Your joining details</a> · Step {{ $position }} of {{ $of }}</p>
        <h1 class="text-2xl font-semibold">{{ $title }}</h1>
        <p class="text-sm text-ink-muted">Fields marked * are needed before you can submit. You can save without them.</p>
    </div>

    <form method="POST" action="{{ route('portal.preboarding.update', $page) }}" class="flex flex-col gap-6">
        @csrf
        @method('PUT')

        @foreach ($sections as $section)
            @if ($section === 'address')
                @php($same = old('same_address', ($details['address']['current'] ?? null) !== null && array_filter($details['address']['current']) !== [] && $details['address']['current'] == ($details['address']['permanent'] ?? null)))
                <x-portal.card title="Current address">
                    @include('portal.preboarding.fields', ['section' => $section, 'name' => 'address[current]', 'path' => 'address.current', 'values' => $details['address']['current'] ?? OnboardingSections::startingValues('address')])
                </x-portal.card>
                <x-portal.card title="Permanent address">
                    <label class="mb-4 flex items-center gap-2 text-sm">
                        <input type="checkbox" name="same_address" value="1" @checked($same) class="rounded border-line">
                        Same as the current address (what is written below is then ignored)
                    </label>
                    @include('portal.preboarding.fields', ['section' => $section, 'name' => 'address[permanent]', 'path' => 'address.permanent', 'values' => $details['address']['permanent'] ?? OnboardingSections::startingValues('address')])
                </x-portal.card>
            @elseif (isset(OnboardingSections::ROWS[$section]))
                @if ($section === 'previous_employment')
                    <x-portal.card>
                        <label class="flex items-center gap-2 text-sm font-medium">
                            <input type="checkbox" name="is_fresher" value="1" @checked(old('is_fresher', $details['is_fresher'] ?? false)) class="rounded border-line">
                            This is my first job (leave the rest empty)
                        </label>
                    </x-portal.card>
                @endif
                @php($entered = array_values((array) old($section, $details[$section] ?? [])))
                @for ($row = 0; $row < min(OnboardingSections::MAX_ROWS, max(count($entered), $section === $sections[0] || $entered === [] ? $rows : 1, 1)); $row++)
                    <x-portal.card :title="count($sections) > 1 || $row > 0 ? ucfirst(OnboardingSections::ROWS[$section]).' '.($row + 1) : null">
                        @include('portal.preboarding.fields', ['name' => "{$section}[{$row}]", 'path' => "{$section}.{$row}", 'values' => $entered[$row] ?? []])
                    </x-portal.card>
                @endfor
                <div>
                    <button type="submit" name="add" value="{{ $section }}" class="rounded-lg border border-line px-4 py-2 text-sm font-semibold hover:bg-surface-muted">Save and add another {{ OnboardingSections::ROWS[$section] }}</button>
                    <p class="mt-1 text-xs text-ink-muted">To remove one, empty its fields and save.</p>
                </div>
            @else
                <x-portal.card>
                    @include('portal.preboarding.fields', ['name' => $section, 'path' => $section, 'values' => $details[$section] ?? OnboardingSections::startingValues($section)])
                </x-portal.card>
            @endif
        @endforeach

        <div class="flex flex-wrap gap-3">
            <button type="submit" name="continue" value="1" class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-brand-ink hover:opacity-90">{{ $position < $of ? 'Save and continue' : 'Save' }}</button>
            <button type="submit" class="rounded-lg border border-line px-4 py-2 text-sm font-semibold hover:bg-surface-muted">Save and close</button>
        </div>
    </form>
</x-portal.layout>
