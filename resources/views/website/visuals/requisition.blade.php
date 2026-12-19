<div class="ps-vis">
    <div class="ps-win">
        @include('website.visuals._window', ['title' => 'Requisition · Finance Executive'])
        <div class="ps-v-pad">
            <div class="ps-v-facts">
                <div><span>Department</span><b>Finance</b></div>
                <div><span>Location</span><b>Head office</b></div>
                <div><span>Reason</span><b>New position</b></div>
            </div>
            <ol class="ps-v-chain">
                <li class="is-done"><i>{{ svg('heroicon-m-check') }}</i><div><b>Raised by the hiring manager</b><span>Role, headcount and budget attached</span></div></li>
                <li class="is-done"><i>{{ svg('heroicon-m-check') }}</i><div><b>Department head</b><span>Approved, with remarks</span></div></li>
                <li class="is-now"><i></i><div><b>HR approval</b><span>Waiting for a decision</span></div><em class="ps-v-btn">Approve</em></li>
                <li><i></i><div><b>Recruiting opens</b><span>Posting and pipeline ready to go</span></div></li>
            </ol>
        </div>
    </div>
    @include('website.visuals._float', ['pos' => 'is-br', 'icon' => 'heroicon-m-document-magnifying-glass', 'title' => 'Every decision recorded', 'sub' => 'Who, when and why'])
</div>
