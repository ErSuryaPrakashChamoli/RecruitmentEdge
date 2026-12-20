@php
    use App\Services\OnboardingSections;
@endphp

<div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
    @foreach (OnboardingSections::fields($section) as $field => $definition)
        @php
            $secret = $section === 'statutory';
            $stored = $values[$field] ?? null;
            $value = old("{$path}.{$field}", $secret ? null : $stored);
            $id = str_replace('.', '-', "{$path}.{$field}");
            $options = isset($definition['options']) ? OnboardingSections::options($definition['options']) : [];
        @endphp
        @if ($definition['type'] === 'checkbox')
            <label class="flex items-center gap-2 self-end pb-2 text-sm">
                <input type="checkbox" name="{{ $name }}[{{ $field }}]" value="1" @checked($value) class="rounded border-line">
                {{ $definition['label'] }}
            </label>
        @else
            <div class="flex flex-col gap-1 text-sm">
                <label for="{{ $id }}" class="font-medium">{{ $definition['label'] }}{{ ($definition['required'] ?? false) ? ' *' : '' }}</label>
                @if ($definition['type'] === 'select')
                    <select id="{{ $id }}" name="{{ $name }}[{{ $field }}]" class="@include('portal.partials.input-class')">
                        <option value="">Choose</option>
                        @foreach ($options as $code => $label)
                            <option value="{{ $code }}" @selected((string) $value === (string) $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                @else
                    <input id="{{ $id }}" type="{{ $definition['type'] }}" name="{{ $name }}[{{ $field }}]" value="{{ $value }}" autocomplete="off" @if ($definition['type'] === 'text' && ! $secret) autocapitalize="words" @endif
                        @if ($options !== []) list="{{ $id }}-options" @endif
                        @if ($secret && filled($stored)) placeholder="Saved, ends in {{ mb_substr($stored, -4) }}. Leave empty to keep it." @endif
                        class="@include('portal.partials.input-class')">
                    @if ($options !== [])
                        <datalist id="{{ $id }}-options">@foreach ($options as $label)<option value="{{ $label }}"></option>@endforeach</datalist>
                    @endif
                @endif
                @if (isset($definition['help']))
                    <p class="text-xs text-ink-muted">{{ $definition['help'] }}</p>
                @endif
                @error("{$path}.{$field}")
                    <p class="text-xs text-danger">{{ $message }}</p>
                @enderror
            </div>
        @endif
    @endforeach
</div>
