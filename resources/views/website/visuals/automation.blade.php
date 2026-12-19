<div class="ps-vis">
    <div class="ps-v-flow">
        <div class="ps-v-step" data-hue="sky"><i>{{ svg('heroicon-m-bolt') }}</i><div><span>When</span><b>An offer is released</b></div></div>
        <div class="ps-v-step" data-hue="amber"><i>{{ svg('heroicon-m-clock') }}</i><div><span>If</span><b>No answer before the expiry date nears</b></div></div>
        <div class="ps-v-fork">
            <div class="ps-v-step" data-hue="teal"><i>{{ svg('heroicon-m-envelope') }}</i><div><span>Then</span><b>Message the candidate</b></div></div>
            <div class="ps-v-step" data-hue="violet"><i>{{ svg('heroicon-m-bell-alert') }}</i><div><span>And</span><b>Create a follow-up</b></div></div>
        </div>
    </div>
    @include('website.visuals._float', ['pos' => 'is-br', 'icon' => 'heroicon-m-check', 'tone' => 'is-mint', 'title' => 'Run recorded', 'sub' => 'Outcome kept in the history'])
</div>
