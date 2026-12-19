<div class="ps-vis">
    <div class="ps-v-shield">
        <span class="ps-v-shield-core">{{ svg('heroicon-o-shield-check') }}</span>
        <div class="ps-win">
            @include('website.visuals._window', ['title' => 'Audit trail'])
            <div class="ps-v-pad">
                @foreach ([['heroicon-m-finger-print', 'Signed in', 'Authenticator code verified', 'teal'], ['heroicon-m-check-badge', 'Requisition approved', 'Remarks kept with the decision', 'violet'], ['heroicon-m-lock-closed', 'Resume opened', 'Through a short-lived signed link', 'navy'], ['heroicon-m-arrow-down-tray', 'Report exported', 'Recorded with the person and time', 'amber']] as [$icon, $event, $detail, $hue])
                    <div class="ps-v-row" data-hue="{{ $hue }}"><span class="ps-v-square">{{ svg($icon) }}</span><span class="ps-v-grow"><b>{{ $event }}</b><span>{{ $detail }}</span></span></div>
                @endforeach
            </div>
        </div>
    </div>
</div>
