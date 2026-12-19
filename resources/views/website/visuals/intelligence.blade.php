<div class="ps-vis">
    <div class="ps-win">
        @include('website.visuals._window', ['title' => 'EDGE Intelligence'])
        <div class="ps-v-pad ps-v-chat">
            <p class="is-ask">Which positions are at risk this week?</p>
            <div class="is-reply">
                <b>{{ svg('heroicon-m-sparkles') }} Two things need attention</b>
                <div class="ps-v-row" data-hue="amber"><span class="ps-v-square">{{ svg('heroicon-m-clock') }}</span><span class="ps-v-grow"><b>Finance Executive is ageing</b><span>No shortlist since it was approved</span></span></div>
                <div class="ps-v-row" data-hue="coral"><span class="ps-v-square">{{ svg('heroicon-m-bell-alert') }}</span><span class="ps-v-grow"><b>A joiner has gone quiet</b><span>Joining documents still pending</span></span></div>
                <div class="ps-v-evidence"><span>Evidence</span><em>Requisition</em><em>Pipeline</em><em>Joining</em></div>
            </div>
        </div>
    </div>
    @include('website.visuals._float', ['pos' => 'is-br', 'icon' => 'heroicon-m-hand-raised', 'title' => 'A person approves', 'sub' => 'The copilot never acts alone'])
</div>
