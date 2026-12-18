<div class="ps-vis">
    <div class="ps-win">
        @include('website.visuals._window', ['title' => 'Hiring funnel'])
        <div class="ps-v-pad">
            <div class="ps-v-funnel">
                @foreach ([['Applied', 100], ['Screened', 74], ['Interviewed', 48], ['Offered', 27], ['Joined', 20]] as $n => [$stage, $width])
                    <div style="--w: {{ $width }}%; --n: {{ $n }}"><span>{{ $stage }}</span><i></i></div>
                @endforeach
            </div>
            <div class="ps-v-chart">
                <span>Time to hire</span>
                <svg viewBox="0 0 320 74" preserveAspectRatio="none"><path class="is-area" d="M0 18C30 14 50 30 80 28s50 6 80 14 50-6 80 8 50 10 80 10v14H0Z"/><path class="is-line" d="M0 18C30 14 50 30 80 28s50 6 80 14 50-6 80 8 50 10 80 10"/></svg>
            </div>
        </div>
    </div>
    @include('website.visuals._float', ['pos' => 'is-tr', 'icon' => 'heroicon-m-funnel', 'tone' => 'is-mint', 'title' => 'By source', 'sub' => 'See which channels hire'])
</div>
