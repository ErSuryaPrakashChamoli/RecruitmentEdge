<div class="ps-vis">
    <div class="ps-v-letter">
        <div class="ps-v-letter-head"><span class="ps-v-square">{{ svg('heroicon-m-document-check') }}</span><div><b>Offer of employment</b><span>From your own template</span></div></div>
        <p class="ps-v-lines"><i style="width: 36%"></i></p>
        <p class="ps-v-lines"><i style="width: 96%"></i><i style="width: 90%"></i><i style="width: 68%"></i></p>
        <div class="ps-v-fields">
            <span>{role}</span><span>{joining date}</span><span>{compensation}</span>
        </div>
        <p class="ps-v-lines"><i style="width: 94%"></i><i style="width: 82%"></i></p>
        <div class="ps-v-sign"><svg viewBox="0 0 120 34" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 24c8-18 14-20 15-12s-9 16-4 16 12-18 17-18-6 16 0 16 9-10 14-10 1 9 7 9 9-7 16-7 8 6 16 5 12-5 31-6"/></svg><span>Authorised signatory</span></div>
    </div>
    <div class="ps-float is-br is-card is-track">
        @foreach ([['Draft', true], ['Released', true], ['Accepted', true], ['Joining created', false]] as [$state, $done])
            <p @class(['is-on' => $done])><i></i><span>{{ $state }}</span></p>
        @endforeach
    </div>
</div>
