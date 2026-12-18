<div class="ps-vis">
    <div class="ps-win">
        @include('website.visuals._window', ['title' => 'Targets and incentives'])
        <div class="ps-v-pad">
            <div class="ps-v-rings">
                @foreach ([['Screenings', 82, 'teal'], ['Interviews', 64, 'violet'], ['Joinings', 46, 'amber']] as [$label, $value, $hue])
                    <div data-hue="{{ $hue }}"><svg viewBox="0 0 64 64"><circle cx="32" cy="32" r="26"/><circle cx="32" cy="32" r="26" pathLength="100" stroke-dasharray="{{ $value }} 100"/></svg><span>{{ $label }}</span></div>
                @endforeach
            </div>
            @foreach ([['Joining confirmed', 'Incentive calculated', 'is-ok'], ['Manager review', 'Approved', 'is-ok'], ['Finance', 'Ready to pay', 'is-now']] as [$step, $state, $tone])
                <div class="ps-v-row"><span class="ps-v-dot {{ $tone }}"></span><span class="ps-v-grow"><b>{{ $step }}</b></span><span class="ps-v-tag {{ $tone }}">{{ $state }}</span></div>
            @endforeach
        </div>
    </div>
    @include('website.visuals._float', ['pos' => 'is-br', 'icon' => 'heroicon-m-document-text', 'title' => 'My statement', 'sub' => 'Each recruiter sees their own'])
</div>
