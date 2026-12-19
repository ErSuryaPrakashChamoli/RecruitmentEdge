<div class="ps-vis">
    <div class="ps-win">
        @include('website.visuals._window', ['title' => 'Interviews · This week'])
        <div class="ps-v-week">
            @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri'] as $day)<p>{{ $day }}</p>@endforeach
            <div class="ps-v-slot" data-hue="amber" style="grid-area: 2 / 1 / 4 / 2"><b>Round 1</b><span>Video</span></div>
            <div class="ps-v-slot" data-hue="teal" style="grid-area: 3 / 2 / 5 / 3"><b>Panel</b><span>In person</span></div>
            <div class="ps-v-slot is-open" style="grid-area: 2 / 3 / 3 / 4"><span>Open slot</span></div>
            <div class="ps-v-slot" data-hue="violet" style="grid-area: 4 / 3 / 6 / 4"><b>Round 2</b><span>Video</span></div>
            <div class="ps-v-slot" data-hue="sky" style="grid-area: 2 / 4 / 4 / 5"><b>Round 1</b><span>Phone</span></div>
            <div class="ps-v-slot is-open" style="grid-area: 4 / 4 / 5 / 5"><span>Open slot</span></div>
            <div class="ps-v-slot" data-hue="coral" style="grid-area: 3 / 5 / 5 / 6"><b>Final</b><span>Panel</span></div>
        </div>
    </div>
    <div class="ps-float is-br is-card">
        <b>Scorecard</b>
        @foreach ([['Role knowledge', 4], ['Communication', 5], ['Problem solving', 4]] as [$skill, $score])
            <p><span>{{ $skill }}</span><i>@for ($star = 1; $star <= 5; $star++)<u @class(['is-on' => $star <= $score])></u>@endfor</i></p>
        @endforeach
    </div>
</div>
