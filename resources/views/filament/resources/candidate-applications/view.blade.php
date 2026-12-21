<x-filament-panels::page>
    @php
        $record = $this->getRecord();
        $candidate = $record->candidate;
    @endphp

    {{-- Header --}}
    <div class="rounded-xl border border-gray-100 bg-white p-5 shadow-sm dark:border-white/5 dark:bg-gray-900">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="flex items-center gap-4">
                <x-recruitment.avatar-initials :name="$candidate->full_name" size="md" />
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $record->requisition->designation?->name ?? $record->requisition->code }}</h2>
                        <x-filament::badge :color="$record->current_stage->color()">{{ $record->current_stage->label() }}</x-filament::badge>
                        <x-filament::badge :color="$record->priority->color()" size="xs">{{ $record->priority->label() }}</x-filament::badge>
                    </div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        {{ collect([$record->application_code, $record->requisition->code, $record->requisition->department?->name, $record->requisition->location?->name])->filter()->implode(' · ') }}
                    </p>
                    <p class="mt-1 text-xs text-gray-400 dark:text-gray-500">
                        Recruiter: {{ $record->recruiter->fullName() }} &middot; Source: {{ $candidate->source?->name ?? '—' }}
                    </p>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-1.5">
                @if ($candidate->mobile)
                    <x-filament::icon-button icon="heroicon-o-phone" label="Call" tooltip="Call" tag="a" :href="'tel:'.$candidate->mobile" />
                @endif
                @if ($whatsAppUrl = $candidate->whatsAppUrl())
                    <x-filament::icon-button
                        icon="heroicon-o-chat-bubble-left-right"
                        label="WhatsApp"
                        tooltip="WhatsApp"
                        tag="a"
                        :href="$whatsAppUrl"
                        target="_blank"
                    />
                @endif
                @if ($candidate->email)
                    <x-filament::icon-button icon="heroicon-o-envelope" label="Email" tooltip="Email" tag="a" :href="'mailto:'.$candidate->email" />
                @endif

                @if ($this->scheduleInterviewAction()->isVisible())
                    <x-filament::button size="sm" color="gray" icon="heroicon-o-calendar-days" wire:click="mountAction('scheduleInterview')">
                        Schedule Interview
                    </x-filament::button>
                @endif
                @if ($this->addFollowupAction()->isVisible())
                    <x-filament::button size="sm" color="gray" icon="heroicon-o-bell-alert" wire:click="mountAction('addFollowup')">
                        Add Follow-up
                    </x-filament::button>
                @endif
            </div>
        </div>

        {{-- Journey --}}
        <div class="mt-5 overflow-x-auto pb-1">
            <div class="flex min-w-max items-center">
                @foreach ($this->getJourneySteps() as $step)
                    <div class="flex items-center">
                        <div class="flex flex-col items-center gap-1">
                            <span @class([
                                'flex h-6 w-6 items-center justify-center rounded-full text-xs font-semibold',
                                'bg-emerald-500 text-white' => $step['state'] === 'completed',
                                'bg-primary-600 text-white ring-4 ring-primary-100 dark:ring-primary-500/20' => $step['state'] === 'current',
                                'bg-rose-500 text-white' => $step['state'] === 'terminal',
                                'bg-gray-200 text-gray-500 dark:bg-white/10 dark:text-gray-400' => $step['state'] === 'upcoming',
                            ])>
                                @if ($step['state'] === 'completed')
                                    <x-filament::icon icon="heroicon-o-check" class="h-3.5 w-3.5" />
                                @else
                                    &nbsp;
                                @endif
                            </span>
                            <span @class([
                                'w-16 shrink-0 text-center text-[10px] leading-tight',
                                'text-gray-700 dark:text-gray-300' => in_array($step['state'], ['completed', 'current', 'terminal']),
                                'text-gray-400 dark:text-gray-600' => $step['state'] === 'upcoming',
                                'font-semibold' => $step['state'] === 'current',
                            ])>
                                {{ $step['label'] }}
                            </span>
                        </div>

                        @if (! $loop->last)
                            <span class="mx-1 h-px w-6 shrink-0 bg-gray-200 dark:bg-white/10"></span>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>

        {{-- Next action --}}
        @if ($record->next_followup_at)
            <div class="mt-4 flex items-center justify-between gap-3 rounded-lg bg-amber-50 px-3 py-2 dark:bg-amber-500/10">
                <p class="text-sm text-amber-800 dark:text-amber-300">
                    <span class="font-semibold">Next action:</span> Follow up {{ $record->next_followup_at->diffForHumans() }}
                    ({{ $record->next_followup_at->format('d M Y, h:i A') }})
                </p>
                <x-filament::button size="xs" color="warning" outlined wire:click="mountAction('updateNextFollowup')">
                    Update
                </x-filament::button>
            </div>
        @endif
    </div>

    {{-- Interview ratings --}}
    @if (\App\Filament\Support\InterviewRatings::canView($record))
        <x-filament::section heading="Interview Ratings" description="Every round's ratings and how they add up" class="mt-6" collapsible>
            @include('filament.components.interview-ratings', ['summary' => \App\Filament\Support\InterviewRatings::summary($record)])
        </x-filament::section>
    @endif

    {{-- Timeline --}}
    <x-filament::section heading="Recruitment Timeline" description="Every event on this application, most recent first" class="mt-6">
        <x-recruitment.timeline :events="$this->getTimeline()" />
    </x-filament::section>

    <div class="mt-6">
        {{ $this->content }}
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
