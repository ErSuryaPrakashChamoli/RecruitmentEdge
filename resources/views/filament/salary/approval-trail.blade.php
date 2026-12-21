{{-- The levels a salary goes through (SalaryApprovalTrail). $rows: position, name, who, status, color, remarks, changes. --}}
<ol class="space-y-4 text-sm text-gray-950 dark:text-white">
    @foreach ($rows as $row)
        <li class="flex gap-3">
            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-100 text-xs font-medium text-gray-700 dark:bg-white/10 dark:text-gray-200" aria-hidden="true">{{ $row['position'] }}</span>
            <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-medium">{{ $row['name'] }}</span>
                    @if ($row['status'] !== null)
                        <x-filament::badge :color="$row['color']" size="sm">{{ $row['status'] }}</x-filament::badge>
                    @endif
                </div>
                <p class="text-gray-500 dark:text-gray-400">{{ $row['who'] }}</p>
                @if ($row['remarks'] !== null)
                    <p class="mt-1 whitespace-pre-line">“{{ $row['remarks'] }}”</p>
                @endif
                @if ($row['changes'] !== [])
                    <dl class="mt-2 space-y-1 rounded-lg bg-amber-50 px-3 py-2 text-amber-900 dark:bg-amber-500/10 dark:text-amber-200">
                        @foreach ($row['changes'] as $change)
                            <div>
                                <dt class="inline font-medium">{{ $change['label'] }}:</dt>
                                <dd class="inline tabular-nums">{{ $change['before'] }} → {{ $change['after'] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            </div>
        </li>
    @endforeach
</ol>
