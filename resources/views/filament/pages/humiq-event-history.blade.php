{{-- One HumIQ outbox event: every delivery attempt with HumIQ's answer, and the documents handed over with it (never a link). --}}
<div class="space-y-6 text-sm">
    <dl class="grid grid-cols-2 gap-x-6 gap-y-2 sm:grid-cols-4">
        <div>
            <dt class="text-xs text-gray-500 dark:text-gray-400">Status</dt>
            <dd><x-filament::badge :color="$event->status->color()">{{ $event->status->label() }}</x-filament::badge></dd>
        </div>
        <div>
            <dt class="text-xs text-gray-500 dark:text-gray-400">Committed</dt>
            <dd class="text-gray-950 dark:text-white">{{ $event->occurred_at?->toDayDateTimeString() }}</dd>
        </div>
        <div>
            <dt class="text-xs text-gray-500 dark:text-gray-400">HumIQ event</dt>
            <dd class="text-gray-950 dark:text-white">{{ $event->humiq_event_id ?? '—' }}{{ $event->humiq_status ? ' · '.$event->humiq_status : '' }}</dd>
        </div>
        <div>
            <dt class="text-xs text-gray-500 dark:text-gray-400">Manual retries</dt>
            <dd class="text-gray-950 dark:text-white">{{ (int) $event->manual_retries }}</dd>
        </div>
    </dl>

    <div>
        <h3 class="mb-2 font-medium text-gray-950 dark:text-white">Attempts</h3>
        @if ($attempts->isEmpty())
            <p class="text-gray-500 dark:text-gray-400">Not sent yet.</p>
        @else
            <table class="w-full text-left">
                <thead class="text-xs text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="py-1 pe-3">#</th>
                        <th class="py-1 pe-3">When</th>
                        <th class="py-1 pe-3">Answer</th>
                        <th class="py-1 pe-3">Error</th>
                        <th class="py-1 pe-3">Retried</th>
                        <th class="py-1">Time</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                    @foreach ($attempts as $attempt)
                        <tr>
                            <td class="py-1 pe-3">{{ $attempt->attempt }}</td>
                            <td class="py-1 pe-3">{{ $attempt->attempted_at?->toDayDateTimeString() }}</td>
                            <td class="py-1 pe-3">{{ $attempt->response_status ?? 'No answer' }}</td>
                            <td class="py-1 pe-3">
                                @if ($attempt->error_code)
                                    <span class="font-mono text-xs">{{ $attempt->error_code }}</span>
                                    <span class="text-gray-500 dark:text-gray-400">{{ $attempt->error_message }}</span>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="py-1 pe-3">{{ $attempt->error_code ? ($attempt->retryable ? 'Yes' : 'No') : '—' }}</td>
                            <td class="py-1">{{ $attempt->duration_ms !== null ? $attempt->duration_ms.' ms' : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    <div>
        <h3 class="mb-2 font-medium text-gray-950 dark:text-white">Documents handed over</h3>
        @if ($documents->isEmpty())
            <p class="text-gray-500 dark:text-gray-400">None with this event.</p>
        @else
            <table class="w-full text-left">
                <thead class="text-xs text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="py-1 pe-3">Document</th>
                        <th class="py-1 pe-3">SHA-256</th>
                        <th class="py-1 pe-3">Link expires</th>
                        <th class="py-1">Transfer</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                    @foreach ($documents as $document)
                        <tr>
                            <td class="py-1 pe-3">{{ $document->file_name }} <span class="text-gray-500 dark:text-gray-400">({{ \Illuminate\Support\Number::fileSize((int) $document->size) }})</span></td>
                            <td class="py-1 pe-3 font-mono text-xs" title="{{ $document->sha256 }}">{{ \Illuminate\Support\Str::limit($document->sha256, 16) }}</td>
                            <td class="py-1 pe-3">{{ $document->expires_at?->toDayDateTimeString() }}</td>
                            <td class="py-1">
                                @php($transferStatus = $document->transferStatus())
                                <x-filament::badge :color="match ($transferStatus) { 'fetched' => 'success', 'expired' => 'warning', default => 'gray' }">
                                    {{ match ($transferStatus) { 'fetched' => 'Fetched '.$document->fetch_count.'×', 'expired' => 'Expired unfetched', default => 'Offered' } }}
                                </x-filament::badge>
                                @if (in_array($document->humiq_transfer, ['failed', 'refused'], true))
                                    <p class="mt-1 text-xs text-danger-600 dark:text-danger-400">Not taken by HumIQ{{ filled($document->humiq_problem) ? ': '.$document->humiq_problem : '' }}</p>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
