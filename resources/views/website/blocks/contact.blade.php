{{--
    The "talk to sales" form: posts to website.enquiry (rate-limited, a hidden field for bots, campaign attribution
    filled by site.js) and shows the block's thank-you after. Name, work e-mail and company are required; the phone
    follows the block's `phone` setting (required, optional or hidden).
--}}
@php
    use App\Services\Website\SiteLegal;
    use App\Services\Website\WebsiteEnquiryService;
    $points = array_values(array_filter((array) ($d['points'] ?? []), fn ($point) => is_array($point) && filled($point['text'] ?? null)));
    $bag = ($errors ?? new \Illuminate\Support\ViewErrorBag)->getBag('enquiry');
    $sent = (bool) session('website.enquiry_sent');
    $phoneMode = in_array($d['phone'] ?? 'optional', ['required', 'optional', 'hidden'], true) ? ($d['phone'] ?? 'optional') : 'optional';
    $isPreview = $preview ?? false;
    $tag = $index === 0 ? 'h1' : 'h2';
    $fields = [
        ['name', 'Full name', 'text', 'name', true, 120, 'heroicon-o-user'],
        ['email', 'Work e-mail', 'email', 'email', true, 190, 'heroicon-o-envelope'],
        ['company', 'Company', 'text', 'organization', true, 160, 'heroicon-o-building-office-2'],
        ['job_title', 'Job title', 'text', 'organization-title', false, 120, 'heroicon-o-briefcase'],
    ];
    if ($phoneMode !== 'hidden') {
        $fields[] = ['phone', 'Phone', 'tel', 'tel', $phoneMode === 'required', 40, 'heroicon-o-phone'];
    }
@endphp
<section class="ps-section ps-contact-section" id="contact">
    <div class="ps-wrap ps-contact">
        <div class="ps-contact-copy">
            @if (filled($d['eyebrow'] ?? null))<p class="ps-eyebrow">{{ $d['eyebrow'] }}</p>@endif
            <{{ $tag }} class="{{ $index === 0 ? 'ps-h1' : 'ps-h2' }}">{{ ($d['heading'] ?? '') ?: 'Talk to us' }}</{{ $tag }}>
            @if (filled($d['text'] ?? null))<p class="ps-lead">{{ $d['text'] }}</p>@endif
            @if ($points !== [])
                <ul class="ps-checks">@foreach ($points as $point)<li>{{ svg('heroicon-m-check', '', ['aria-hidden' => 'true']) }}<span>{{ $point['text'] }}</span></li>@endforeach</ul>
            @endif
        </div>
        @if ($sent)
            <div class="ps-success" role="status" data-ps-lead>
                <i>{{ svg('heroicon-o-check', '', ['aria-hidden' => 'true']) }}</i>
                <h2 class="ps-h3">Message received</h2>
                <p>{{ ($d['success'] ?? '') ?: 'Thank you — we will be in touch.' }}</p>
            </div>
        @else
            <form class="ps-form" method="post" action="{{ route('website.enquiry') }}" data-ps-enquiry>
                @csrf
                <p class="ps-form-note"><span class="ps-req" aria-hidden="true">*</span> Required</p>
                @if ($bag->any())
                    <p class="ps-form-alert" role="alert">Please check the highlighted {{ $bag->count() === 1 ? 'field' : 'fields' }} and send again.</p>
                @endif
                <div class="ps-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
                <input type="hidden" name="attribution" value="" data-ps-attribution>
                @foreach ($fields as [$field, $label, $type, $autocomplete, $required, $max, $icon])
                    <div class="ps-field">
                        <label for="enq-{{ $field }}">{{ $label }} @if ($required)<span class="ps-req" aria-hidden="true">*</span>@else<span class="ps-optional">(optional)</span>@endif</label>
                        <div class="ps-input">
                            {{ svg($icon, '', ['aria-hidden' => 'true']) }}
                            <input id="enq-{{ $field }}" name="{{ $field }}" type="{{ $type }}" autocomplete="{{ $autocomplete }}" value="{{ old($field) }}" maxlength="{{ $max }}"
                                @if ($required) required @endif @if ($bag->has($field)) aria-invalid="true" aria-describedby="enq-{{ $field }}-error" @endif>
                        </div>
                        @if ($bag->has($field))<p class="ps-field-error" id="enq-{{ $field }}-error">{{ $bag->first($field) }}</p>@endif
                    </div>
                @endforeach
                <div class="ps-field">
                    <label for="enq-team_size">Team size <span class="ps-optional">(optional)</span></label>
                    <div class="ps-input">
                        {{ svg('heroicon-o-user-group', '', ['aria-hidden' => 'true']) }}
                        <select id="enq-team_size" name="team_size">
                            <option value="">Choose…</option>
                            @foreach (WebsiteEnquiryService::TEAM_SIZES as $value => $label)<option value="{{ $value }}" @selected(old('team_size') === (string) $value)>{{ $label }} employees</option>@endforeach
                        </select>
                    </div>
                    @if ($bag->has('team_size'))<p class="ps-field-error">{{ $bag->first('team_size') }}</p>@endif
                </div>
                <div class="ps-field is-wide">
                    <label for="enq-message">What would you like to see? <span class="ps-optional">(optional)</span></label>
                    <textarea id="enq-message" name="message" rows="3" maxlength="2000">{{ old('message') }}</textarea>
                    @if ($bag->has('message'))<p class="ps-field-error">{{ $bag->first('message') }}</p>@endif
                </div>
                <div class="ps-form-foot">
                    <button class="ps-btn ps-btn-primary" type="submit" @if ($isPreview) disabled title="Forms are off in preview" @endif>Send message {{ svg('heroicon-m-arrow-right', 'ps-icon', ['aria-hidden' => 'true']) }}</button>
                    <p class="ps-form-legal">We use these details only to reply to you.@if ($site->page(SiteLegal::PRIVACY) !== null) <a href="{{ url('/'.SiteLegal::PRIVACY) }}">Privacy policy</a>@endif</p>
                </div>
            </form>
        @endif
    </div>
</section>
