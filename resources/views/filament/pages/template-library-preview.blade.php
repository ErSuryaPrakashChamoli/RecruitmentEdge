<div class="space-y-4 text-sm text-gray-700 dark:text-gray-300">
    @if ($alreadyAdded)
        <p class="font-medium text-gray-950 dark:text-white">You already have this. Below is the library version; yours may read differently.</p>
    @endif

    @switch($preview['kind'])
        @case('messages')
            <p>Words in [brackets] are filled in for each candidate.</p>
            @foreach ($preview['messages'] as $message)
                <section class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <x-filament::badge color="gray" size="sm" class="w-fit">{{ $message['channel'] }}</x-filament::badge>
                    @if ($message['subject'] !== null)
                        <p class="mt-3 font-semibold text-gray-950 dark:text-white">{{ $message['subject'] }}</p>
                    @endif
                    <p class="mt-2 whitespace-pre-line">{{ $message['body'] }}</p>
                </section>
            @endforeach
            @break

        @case('letter')
            <p>Words in [brackets] are filled in from the offer.</p>
            {{-- Library wording, sanitised by RichContentRenderer::toHtml(). --}}
            <div class="fi-prose rounded-xl border border-gray-200 p-4 dark:border-white/10">{!! $preview['html'] !!}</div>
            @break

        @case('stages')
            <p>Candidates pass through these stages one at a time, in this order.</p>
            <ol class="divide-y divide-gray-100 rounded-xl border border-gray-200 dark:divide-white/5 dark:border-white/10">
                @foreach ($preview['stages'] as $stage)
                    <li class="flex items-center gap-3 px-4 py-2">
                        <span class="w-6 text-right text-xs text-gray-500 dark:text-gray-400">{{ $loop->iteration }}</span>
                        <span class="flex-1 font-medium text-gray-950 dark:text-white">{{ $stage['name'] }}</span>
                        @if ($stage['hours'] !== null)
                            <span class="text-xs text-gray-500 dark:text-gray-400">within {{ $stage['hours'] }} hours</span>
                        @endif
                    </li>
                @endforeach
            </ol>
            @break

        @case('list')
            <ul class="divide-y divide-gray-100 rounded-xl border border-gray-200 dark:divide-white/5 dark:border-white/10">
                @foreach ($preview['rows'] as $row)
                    <li class="px-4 py-2">
                        <p class="font-medium text-gray-950 dark:text-white">{{ $row['name'] }}</p>
                        @if ($row['detail'] !== null)
                            <p class="mt-1 text-xs">{{ $row['detail'] }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
            @break

        @case('columns')
            <p>The first row holds these headings. Fill one row per person below it.</p>
            <div class="flex flex-wrap gap-2">
                @foreach ($preview['columns'] as $heading)
                    <x-filament::badge color="gray">{{ $heading }}</x-filament::badge>
                @endforeach
            </div>
            @break

        @case('job')
            <p class="font-medium text-gray-950 dark:text-white">{{ $preview['summary'] }}</p>
            <div class="whitespace-pre-line rounded-xl border border-gray-200 p-4 dark:border-white/10">{{ $preview['description'] }}</div>
            <p class="text-xs text-gray-500 dark:text-gray-400">Location and experience are shown from the position itself.</p>
            @break
    @endswitch

    <p class="text-xs text-gray-500 dark:text-gray-400">Find it later: <span class="font-medium text-gray-700 dark:text-gray-300">{{ $location }}</span></p>
</div>
