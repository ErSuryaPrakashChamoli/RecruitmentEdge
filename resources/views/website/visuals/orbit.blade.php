<div class="ps-vis">
    <div class="ps-orbit">
        <div class="ps-orbit-ring" style="--i: 0%; --t: 90s">
            @foreach ([['heroicon-o-clipboard-document-check', 0], ['heroicon-o-megaphone', 120], ['heroicon-o-user-plus', 240]] as [$icon, $angle])<span style="--a: {{ $angle }}deg">{{ svg($icon) }}</span>@endforeach
        </div>
        <div class="ps-orbit-ring" style="--i: 17%; --t: 70s">
            @foreach ([['heroicon-o-view-columns', 60], ['heroicon-o-calendar-days', 240]] as [$icon, $angle])<span style="--a: {{ $angle }}deg">{{ svg($icon) }}</span>@endforeach
        </div>
        <div class="ps-orbit-ring" style="--i: 32%; --t: 50s">
            @foreach ([['heroicon-o-document-check', 150], ['heroicon-o-arrows-right-left', 330]] as [$icon, $angle])<span style="--a: {{ $angle }}deg">{{ svg($icon) }}</span>@endforeach
        </div>
        <div class="ps-orbit-core"><svg viewBox="0 0 32 32"><path d="M10 24V8.5h7a4.75 4.75 0 0 1 0 9.5h-7" fill="none" stroke="#fff" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/><path d="m16.4 18 5.3 6" fill="none" class="ps-mark-edge" stroke-width="2.6" stroke-linecap="round"/></svg></div>
    </div>
</div>
