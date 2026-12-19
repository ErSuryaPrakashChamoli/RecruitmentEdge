{{-- Rows the candidate can add ($rows, the name they are posted under): $view draws one, with __i__ for its number. --}}
<div data-repeat="{{ $rows }}" data-min="{{ $min }}" data-max="{{ $max }}" class="flex flex-col gap-4">
    <div data-rows class="flex flex-col gap-4"></div>
    <template>
        <div data-row class="flex flex-col gap-4 rounded-xl border border-line bg-surface p-4">
            <div class="flex items-center justify-between gap-3">
                <h3 class="font-semibold" data-row-title data-text="{{ $rowTitle }}"></h3>
                <button type="button" data-remove class="rounded-md px-2 py-1 text-sm text-danger underline">Remove</button>
            </div>
            @include($view, ['name' => "{$rows}[__i__]"])
        </div>
    </template>
    <button type="button" data-add class="min-h-12 rounded-lg border border-dashed border-line px-4 py-2 text-base font-medium text-brand">+ {{ $addLabel }}</button>
</div>
