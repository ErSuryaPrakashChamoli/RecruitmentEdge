{{--
    One question: $name as posted ("jobs[__i__][company]"), $label and $type (text, lines, tel, email, amount, pin, marks, aadhaar, select, cards, month).
    Optional: $case (person or words: the name puts itself right, name-case.js), $options (value => label), $required (default true), $help, $value, $placeholder, $check (a rule of information-form.js), $list, $autocomplete.
--}}
@php
    $required ??= true;
    $path = str_replace(['][', '[', ']'], ['.', '.', ''], $name);
    $id = 'f-'.str_replace([' ', '.'], '-', $path);
    $control = 'w-full rounded-lg border border-line bg-surface px-3 py-3 text-base text-ink placeholder:text-ink-muted focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30 aria-invalid:border-danger';
    $grouped = in_array($type, ['cards', 'month'], true);
@endphp
<div data-field="{{ $path }}" @if ($required) data-required @endif @isset($check) data-check="{{ $check }}" @endisset class="flex min-w-0 flex-col gap-1.5" @if ($grouped) role="group" aria-labelledby="{{ $id }}-label" @endif>
    <{{ $grouped ? 'span' : 'label' }} id="{{ $id }}-label" @unless ($grouped) for="{{ $id }}" @endunless data-label class="text-sm font-medium">{{ $label }}@unless ($required) <span class="font-normal text-ink-muted">(optional)</span>@endunless</{{ $grouped ? 'span' : 'label' }}>

    @switch ($type)
        @case('select')
            <select id="{{ $id }}" name="{{ $name }}" aria-describedby="{{ $id }}-note" class="{{ $control }}">
                <option value="">Choose</option>
                @foreach ($options as $option => $text)
                    <option value="{{ $option }}" @selected((string) ($value ?? '') === (string) $option)>{{ $text }}</option>
                @endforeach
            </select>
            @break
        @case('cards')
            <div class="grid grid-cols-2 gap-2">
                @foreach ($options as $option => $text)
                    <label class="flex min-h-12 cursor-pointer items-center gap-2.5 rounded-lg border border-line bg-surface px-3 py-2.5 text-base has-checked:border-brand has-checked:bg-brand-soft has-checked:font-medium has-focus-visible:ring-2 has-focus-visible:ring-brand/40">
                        <input type="radio" name="{{ $name }}" value="{{ $option }}" class="size-4 shrink-0 accent-brand">
                        <span>{{ $text }}</span>
                    </label>
                @endforeach
            </div>
            @break
        @case('month')
            <div class="grid grid-cols-2 gap-2">
                <select name="{{ $name }}[m]" aria-label="{{ $label }}: month" class="{{ $control }}">
                    <option value="">Month</option>
                    @foreach (range(1, 12) as $month)
                        <option value="{{ $month }}">{{ date('F', mktime(0, 0, 0, $month, 1, 2000)) }}</option>
                    @endforeach
                </select>
                <select name="{{ $name }}[y]" aria-label="{{ $label }}: year" class="{{ $control }}">
                    <option value="">Year</option>
                    @foreach (range($year, $year - 50) as $each)
                        <option value="{{ $each }}">{{ $each }}</option>
                    @endforeach
                </select>
            </div>
            @break
        @case('lines')
            {{-- Text that runs long, like an address: it wraps and grows instead of scrolling out of sight, but stays one line of text. --}}
            <textarea id="{{ $id }}" name="{{ $name }}" rows="2" maxlength="255" aria-describedby="{{ $id }}-note" data-one-line
                @isset($case) data-case="{{ $case }}" autocapitalize="words" @endisset
                placeholder="{{ $placeholder ?? '' }}" autocomplete="{{ $autocomplete ?? 'off' }}" class="{{ $control }} field-sizing-content min-h-18 resize-none">{{ $value ?? '' }}</textarea>
            @break
        @default
            <input id="{{ $id }}" name="{{ $name }}" value="{{ $value ?? '' }}" aria-describedby="{{ $id }}-note" maxlength="{{ $type === 'aadhaar' ? 14 : 255 }}"
                type="{{ in_array($type, ['tel', 'email'], true) ? $type : 'text' }}"
                @if (in_array($type, ['amount', 'pin', 'aadhaar'], true)) inputmode="numeric" @elseif ($type === 'marks') inputmode="decimal" @endif
                @if (in_array($type, ['amount', 'aadhaar'], true)) data-{{ $type }} @endif
                @isset($case) data-case="{{ $case }}" autocapitalize="words" @endisset
                @isset($list) list="{{ $list }}" @endisset
                placeholder="{{ $placeholder ?? '' }}" autocomplete="{{ $autocomplete ?? 'off' }}" class="{{ $control }}">
    @endswitch

    <p id="{{ $id }}-note" class="text-sm">
        @isset($help)<span data-help class="text-ink-muted">{{ $help }}</span>@endisset
        <span data-error role="alert" class="text-danger"></span>
    </p>
</div>
