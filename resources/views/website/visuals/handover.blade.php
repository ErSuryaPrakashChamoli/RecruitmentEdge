<div class="ps-vis">
    <div class="ps-v-bridge">
        <div class="ps-v-node">
            <span class="ps-v-square">{{ svg('heroicon-m-identification') }}</span>
            <b>RecruitmentEdge</b><span>Candidate joined</span>
            <ul>@foreach (['Personal details', 'Documents', 'Offer and role', 'Joining date'] as $part)<li>{{ svg('heroicon-m-check') }} {{ $part }}</li>@endforeach</ul>
        </div>
        <div class="ps-v-wire"><i></i><i></i><i></i></div>
        <div class="ps-v-node is-target">
            <span class="ps-v-square">{{ svg('heroicon-m-building-office-2') }}</span>
            <b>HumIQ HCM</b><span>Employee created</span>
            <ul>@foreach (['Employee record', 'Department', 'Reporting line', 'Day one ready'] as $part)<li>{{ svg('heroicon-m-check') }} {{ $part }}</li>@endforeach</ul>
        </div>
    </div>
    @include('website.visuals._float', ['pos' => 'is-bc', 'icon' => 'heroicon-m-arrows-right-left', 'tone' => 'is-mint', 'title' => 'Handed over', 'sub' => 'Nothing typed twice'])
</div>
