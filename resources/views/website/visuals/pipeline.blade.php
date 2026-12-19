<div class="ps-vis">
    <div class="ps-win">
        @include('website.visuals._window', ['title' => 'Finance Executive · Pipeline'])
        <div class="ps-v-board">
            @foreach ([['Screening', 'sky', [['Referral', 72], ['Career site', 58], ['Job board', 66]]], ['Interview', 'violet', [['Round 2', 64], ['Round 1', 78]]], ['Offer', 'teal', [['Released', 70]]]] as [$column, $hue, $cards])
                <div class="ps-v-col" data-hue="{{ $hue }}">
                    <p><i></i>{{ $column }}</p>
                    @foreach ($cards as $n => [$tag, $width])
                        <div class="ps-v-card">
                            <div class="ps-v-person"><span class="ps-v-av"></span><span class="ps-v-lines"><i style="width: {{ $width }}%"></i><i style="width: {{ $width - 22 }}%"></i></span></div>
                            <span class="ps-v-tag">{{ $tag }}</span>
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
    </div>
    @include('website.visuals._float', ['pos' => 'is-bl', 'icon' => 'heroicon-m-calendar-days', 'title' => 'Interview confirmed', 'sub' => 'Candidate chose a slot'])
    @include('website.visuals._float', ['pos' => 'is-tr', 'icon' => 'heroicon-m-bolt', 'tone' => 'is-mint', 'title' => 'Next best action', 'sub' => 'Follow up before it goes cold'])
</div>
