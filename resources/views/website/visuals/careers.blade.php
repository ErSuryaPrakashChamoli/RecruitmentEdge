<div class="ps-vis">
    <div class="ps-v-hub">
        <div class="ps-win">
            @include('website.visuals._window', ['title' => 'Careers'])
            <div class="ps-v-pad">
                @foreach ([['Finance Executive', 'Full time · Head office'], ['Field Sales Officer', 'Full time · Multiple locations'], ['HR Business Partner', 'Full time · Head office']] as $n => [$job, $facts])
                    <div class="ps-v-row"><span class="ps-v-square">{{ svg('heroicon-m-briefcase') }}</span><span class="ps-v-grow"><b>{{ $job }}</b><span>{{ $facts }}</span></span><em class="ps-v-btn {{ $n ? 'is-soft' : '' }}">Apply</em></div>
                @endforeach
            </div>
        </div>
        <ul class="ps-v-channels">
            @foreach (['Career site', 'LinkedIn', 'Indeed', 'Naukri', 'Apna', 'WorkIndia', 'XML feed'] as $channel)<li>{{ $channel }}</li>@endforeach
        </ul>
    </div>
    @include('website.visuals._float', ['pos' => 'is-tr', 'icon' => 'heroicon-m-megaphone', 'tone' => 'is-mint', 'title' => 'Published once', 'sub' => 'Live on every channel you chose'])
</div>
