<div class="ps-vis">
    <div class="ps-v-phone">
        <div class="ps-v-phone-top"><span>Your application</span><b>Finance Executive</b></div>
        <ol class="ps-v-chain">
            <li class="is-done"><i>{{ svg('heroicon-m-check') }}</i><div><b>Application received</b></div></li>
            <li class="is-done"><i>{{ svg('heroicon-m-check') }}</i><div><b>Profile Shortlisted</b></div></li>
            <li class="is-now"><i></i><div><b>Choose an interview slot</b><span>Three times are open</span></div></li>
            <li><i></i><div><b>Offer</b></div></li>
        </ol>
        <div class="ps-v-slots"><em>10:00</em><em class="is-on">11:30</em><em>15:00</em></div>
        <em class="ps-v-btn is-wide">Confirm slot</em>
    </div>
    @include('website.visuals._float', ['pos' => 'is-tr', 'icon' => 'heroicon-m-chat-bubble-left-right', 'tone' => 'is-mint', 'title' => 'Update sent', 'sub' => 'E-mail, SMS or WhatsApp'])
    @include('website.visuals._float', ['pos' => 'is-bl', 'icon' => 'heroicon-m-cloud-arrow-up', 'title' => 'Document uploaded', 'sub' => 'Private to your organisation'])
</div>
