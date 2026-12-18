<div class="ps-vis">
    <div class="ps-win">
        @include('website.visuals._window', ['title' => 'Talent pool · Finance'])
        <div class="ps-v-pad">
            <div class="ps-v-search">{{ svg('heroicon-m-magnifying-glass') }} Skills, location, notice period…</div>
            @foreach ([['Matches this role', 'teal', 88], ['Referred by an employee', 'violet', 72], ['Interviewed before', 'amber', 80], ['Open to offers', 'sky', 64]] as [$reason, $hue, $width])
                <div class="ps-v-row" data-hue="{{ $hue }}"><span class="ps-v-av"></span><span class="ps-v-lines"><i style="width: {{ $width }}%"></i><i style="width: {{ $width - 26 }}%"></i></span><span class="ps-v-tag">{{ $reason }}</span></div>
            @endforeach
        </div>
    </div>
    @include('website.visuals._float', ['pos' => 'is-br', 'icon' => 'heroicon-m-user-plus', 'tone' => 'is-mint', 'title' => 'Duplicate caught', 'sub' => 'Added to the existing profile'])
</div>
