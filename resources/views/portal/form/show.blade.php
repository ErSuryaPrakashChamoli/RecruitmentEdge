@php
    use App\Filament\Resources\Candidates\Schemas\CandidateForm;
    use App\Filament\Support\ProfileOptionLists;
    use App\Filament\Support\ProfileOptionSelect;
    use App\Services\Branding;
    use App\Services\Distribution\CareerApplicationService;
    use App\Services\InformationSheets\InformationSheetFields as Fields;
    use App\Services\InformationSheets\InformationSheetForm;
    use App\Services\InformationSheets\MobileVerification;
    use App\Services\Metrics\MetricPeriod;

    $sheet = $form->sheet;
    $year = MetricPeriod::now()->year;
    $verifiesMobile = app(MobileVerification::class)->isAvailable();
    $occupations = Fields::OCCUPATIONS;
    $states = ProfileOptionLists::statesIn(ProfileOptionLists::HOME_COUNTRY);
    $stateOf = array_filter(array_combine(ProfileOptionSelect::cities(), array_map(ProfileOptionLists::stateOf(...), ProfileOptionSelect::cities())), fn (?string $state): bool => in_array($state, $states, true));
    $choices = fn (array $values): array => array_combine($values, $values);
    $button = 'min-h-12 rounded-lg px-5 py-3 text-base font-semibold disabled:opacity-50';
@endphp

<x-portal.layout title="Information form" section="Information form" :home="request()->fullUrl()">
    <noscript><p class="rounded-lg bg-warning-soft px-4 py-3 text-warning">Please switch on JavaScript in your browser to fill in this form.</p></noscript>

    <form id="information-form" method="POST" action="{{ route('portal.form.submit', array_filter(['code' => $form->recruiter->form_code, 'k' => $sheet !== null ? request()->query('k') : null])) }}"
        enctype="multipart/form-data" novalidate data-draft="{{ substr(sha1(request()->fullUrl()), 0, 16) }}" data-month="{{ Fields::currentMonth() }}" class="mx-auto flex w-full max-w-xl flex-col gap-5 pb-28">
        @csrf
        <input type="hidden" name="submission_key" value="{{ $submissionKey }}">
        <div class="hidden" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
        <datalist id="city-options">@foreach (ProfileOptionSelect::cities() as $city)<option value="{{ $city }}"></option>@endforeach</datalist>
        <script type="application/json" data-states>@json($stateOf)</script>

        <header class="flex flex-col gap-2">
            <div class="flex items-baseline justify-between gap-3 text-sm text-ink-muted">
                <span data-position aria-live="polite"></span>
                <span>Recruiter: {{ $form->recruiter->fullName() }}</span>
            </div>
            <div class="h-1.5 overflow-hidden rounded-full bg-line" aria-hidden="true"><div data-bar class="h-full w-0 rounded-full bg-brand transition-[width]"></div></div>
            <p data-kept hidden class="rounded-lg bg-brand-soft px-3 py-2 text-sm text-ink">We kept what was filled in on this phone before. Not yours? <button type="button" data-restart class="font-semibold text-brand underline">Start again</button></p>
        </header>

        <fieldset data-step class="flex min-w-0 flex-col gap-5">
            <div>
                <h1 data-heading tabindex="-1" class="text-2xl font-semibold outline-none">About you</h1>
                <p class="text-base text-ink-muted">This takes about five minutes. Your answers stay on this phone until you send them.</p>
            </div>
            @include('portal.form.field', ['name' => 'full_name', 'label' => 'Full name, as on your Aadhaar card', 'type' => 'text', 'case' => 'person', 'value' => $sheet?->full_name, 'autocomplete' => 'name'])
            @include('portal.form.field', ['name' => 'mobile', 'label' => 'Mobile number', 'type' => 'tel', 'check' => $verifiesMobile ? 'own-mobile' : 'mobile', 'value' => $sheet?->mobile, 'autocomplete' => 'tel-national'])
            @if ($verifiesMobile)
                @include('portal.form.mobile-code')
            @endif
            @include('portal.form.field', ['name' => 'alternate_mobile', 'label' => 'Another mobile number', 'type' => 'tel', 'check' => 'other-mobile', 'required' => false, 'help' => 'Of a family member or friend, if we cannot reach you.'])
            @include('portal.form.field', ['name' => 'email', 'label' => 'Email address', 'type' => 'email', 'check' => 'email', 'value' => $sheet?->email, 'autocomplete' => 'email'])

            <div data-field="date_of_birth" data-required data-check="date" role="group" aria-labelledby="f-dob-label" class="flex flex-col gap-1.5">
                <span id="f-dob-label" data-label class="text-sm font-medium">Date of birth</span>
                <div class="grid grid-cols-[1fr_1.5fr_1.2fr] gap-2">
                    @foreach (['d' => ['Day', array_combine(range(1, 31), range(1, 31))], 'm' => ['Month', collect(range(1, 12))->mapWithKeys(fn (int $month): array => [$month => date('F', mktime(0, 0, 0, $month, 1, 2000))])->all()], 'y' => ['Year', array_combine(range($year - 15, 1945), range($year - 15, 1945))]] as $part => [$partLabel, $partOptions])
                        <select name="dob[{{ $part }}]" aria-label="{{ $partLabel }} of birth" class="w-full rounded-lg border border-line bg-surface px-2.5 py-3 text-base text-ink focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30 aria-invalid:border-danger">
                            <option value="">{{ $partLabel }}</option>
                            @foreach ($partOptions as $option => $text)<option value="{{ $option }}">{{ $text }}</option>@endforeach
                        </select>
                    @endforeach
                </div>
                <p class="text-sm"><span data-error role="alert" class="text-danger"></span></p>
            </div>

            @include('portal.form.field', ['name' => 'marital_status', 'label' => 'Marital status', 'type' => 'cards', 'options' => $choices(Fields::MARITAL_STATUSES)])
            @include('portal.form.field', ['name' => 'living_with', 'label' => 'You live with', 'type' => 'cards', 'options' => $choices(Fields::LIVING_WITH)])
        </fieldset>

        <fieldset data-step class="flex min-w-0 flex-col gap-5" hidden>
            <h1 data-heading tabindex="-1" class="text-2xl font-semibold outline-none">The job</h1>
            @if ($form->asksPosition())
                @include('portal.form.field', ['name' => 'position', 'label' => 'Position you are applying for', 'type' => 'select', 'options' => [...$form->positions(), Fields::OTHER_POSITION => $form->positions() === [] ? 'I will write it' : 'Another position']])
                <fieldset data-show="position={{ Fields::OTHER_POSITION }}" class="min-w-0">
                    @include('portal.form.field', ['name' => 'position_other', 'label' => 'Which position?', 'type' => 'text', 'case' => 'words', 'placeholder' => 'e.g. Sales Executive'])
                </fieldset>
            @else
                <p class="text-base">You are applying for <strong>{{ InformationSheetForm::positionLabel($sheet->requisition) }}</strong>.</p>
            @endif
            @include('portal.form.field', ['name' => 'expected_salary', 'label' => 'Expected gross salary per month', 'type' => 'rupees', 'check' => 'rupees', 'placeholder' => 'e.g. 25,000', 'help' => 'Before deductions.'])
            @if ($form->asksSource())
                @include('portal.form.field', ['name' => 'source', 'label' => 'How did you hear about us?', 'type' => 'select', 'options' => $form->sources()])
            @endif
            @include('portal.form.field', ['name' => 'experience', 'label' => 'Have you worked before?', 'type' => 'cards', 'options' => ['experienced' => 'Yes, I have experience', 'fresher' => 'No, I am a fresher']])
        </fieldset>

        <fieldset data-step data-show="experience=experienced" class="flex min-w-0 flex-col gap-5" hidden>
            <div>
                <h1 data-heading tabindex="-1" class="text-2xl font-semibold outline-none">Your work</h1>
                <p class="text-base text-ink-muted">Start with your latest company. Add up to {{ Fields::MAX_JOBS }}. We count the months for you.</p>
            </div>
            @include('portal.form.rows', ['rows' => 'jobs', 'view' => 'portal.form.job', 'min' => 1, 'max' => Fields::MAX_JOBS, 'rowTitle' => 'Company', 'addLabel' => 'Add an earlier company', 'reasons' => Fields::LEAVING_REASONS])
            @include('portal.form.field', ['name' => 'notice_period_days', 'label' => 'How soon can you join?', 'type' => 'select', 'options' => CandidateForm::NOTICE_PERIODS])
        </fieldset>

        <fieldset data-step data-show="experience=experienced" class="flex min-w-0 flex-col gap-5" hidden>
            <div>
                <h1 data-heading tabindex="-1" class="text-2xl font-semibold outline-none">Who can we ask about your work?</h1>
                <p class="text-base text-ink-muted">At least one person from your current or last company. Please tell them we may call.</p>
            </div>
            @include('portal.form.rows', ['rows' => 'references', 'view' => 'portal.form.reference', 'min' => 1, 'max' => Fields::MAX_REFERENCES, 'rowTitle' => 'Person', 'addLabel' => 'Add another person', 'relations' => Fields::REFERENCE_RELATIONS])
        </fieldset>

        <fieldset data-step class="flex min-w-0 flex-col gap-5" hidden>
            <h1 data-heading tabindex="-1" class="text-2xl font-semibold outline-none">Your education</h1>
            @include('portal.form.field', ['name' => 'qualification', 'label' => 'Highest qualification', 'type' => 'select', 'options' => $choices(array_keys(Fields::QUALIFICATIONS))])
            @foreach (['10th', '12th', 'Diploma', 'Graduation', 'Post graduation'] as $level)
                <fieldset data-show="qualification={{ implode('|', array_keys(array_filter(Fields::QUALIFICATIONS, fn (array $rows): bool => in_array($level, $rows, true)))) }}" class="flex min-w-0 flex-col gap-4 rounded-xl border border-line bg-surface p-4" hidden disabled data-group="{{ $level }}">
                    <h2 class="font-semibold">{{ $level }}</h2>
                    @isset (Fields::COURSES[$level])
                        @include('portal.form.field', ['name' => "education[{$level}][course]", 'label' => $level === '12th' ? 'Stream' : 'Course', 'type' => 'select', 'options' => $choices(Fields::COURSES[$level])])
                    @endisset
                    @include('portal.form.field', ['name' => "education[{$level}][institute]", 'label' => in_array($level, ['10th', '12th'], true) ? 'School' : 'College or institute', 'type' => 'text', 'case' => 'words'])
                    <div class="grid grid-cols-2 items-start gap-3">
                        @include('portal.form.field', ['name' => "education[{$level}][year]", 'label' => 'Year of passing', 'type' => 'select', 'options' => collect(range($year + (in_array($level, ['10th', '12th'], true) ? 0 : 5), 1965))->mapWithKeys(fn (int $each): array => [$each => $each > $year ? "{$each} (studying)" : (string) $each])->all()])
                        @include('portal.form.field', ['name' => "education[{$level}][marks]", 'label' => '% or CGPA', 'type' => 'marks', 'check' => 'marks', 'placeholder' => 'e.g. 72'])
                    </div>
                </fieldset>
            @endforeach
        </fieldset>

        <fieldset data-step class="flex min-w-0 flex-col gap-6" hidden>
            <h1 data-heading tabindex="-1" class="text-2xl font-semibold outline-none">Your family</h1>
            @include('portal.form.relative', ['name' => 'family[father]', 'title' => 'Father'])
            @include('portal.form.relative', ['name' => 'family[mother]', 'title' => 'Mother'])
            <fieldset data-show="marital_status=Married" class="min-w-0" hidden disabled>
                @include('portal.form.relative', ['name' => 'family[spouse]', 'title' => 'Husband or wife'])
            </fieldset>
            @include('portal.form.rows', ['rows' => 'relatives', 'view' => 'portal.form.other-relative', 'min' => 0, 'max' => Fields::MAX_RELATIVES, 'rowTitle' => 'Brother, sister or child', 'addLabel' => 'Add a brother, sister or child', 'otherRelations' => Fields::OTHER_RELATIONS])
        </fieldset>

        <fieldset data-step class="flex min-w-0 flex-col gap-6" hidden>
            <h1 data-heading tabindex="-1" class="text-2xl font-semibold outline-none">Your address</h1>
            @include('portal.form.address', ['name' => 'address[present]', 'title' => 'Where you live now'])
            <label data-tick class="flex min-h-11 items-center gap-2.5 text-base">
                <input type="checkbox" name="same_address" value="1" class="size-5 shrink-0 accent-brand"> <span data-label>My Aadhaar card has the same address</span>
            </label>
            <fieldset data-show="same_address!=1" class="min-w-0">
                @include('portal.form.address', ['name' => 'address[permanent]', 'title' => 'Permanent address, as on your Aadhaar card'])
            </fieldset>
        </fieldset>

        <fieldset data-step class="flex min-w-0 flex-col gap-6" hidden>
            <h1 data-heading tabindex="-1" class="text-2xl font-semibold outline-none">Photo and signature</h1>

            <div data-field="photo" data-required class="flex flex-col gap-2">
                <span data-label class="text-sm font-medium">Your photo</span>
                <div data-photo class="flex flex-col gap-3">
                    <div data-frame hidden class="relative mx-auto aspect-3/4 w-56 overflow-hidden rounded-xl bg-surface-muted">
                        <video playsinline muted autoplay class="size-full -scale-x-100 object-cover"></video>
                        <img alt="Your photo" class="size-full object-cover" hidden>
                    </div>
                    <p data-photo-help class="text-sm text-ink-muted">Look at the camera, with your face in good light and nobody else in the picture.</p>
                    <button type="button" data-camera class="{{ $button }} border border-brand text-brand">Take my photo</button>
                    <button type="button" data-shoot hidden class="{{ $button }} scroll-mb-28 bg-brand text-brand-ink">Click</button>
                    <label data-pick hidden class="{{ $button }} flex cursor-pointer items-center justify-center border border-brand text-center text-brand has-focus-visible:ring-2 has-focus-visible:ring-brand/40">
                        Open the phone's camera
                        <input type="file" accept="image/jpeg,image/png" capture="user" class="sr-only">
                    </label>
                </div>
                <p class="text-sm"><span data-error role="alert" class="text-danger"></span></p>
            </div>

            <div data-field="resume" class="flex flex-col gap-1.5">
                <label for="f-resume" data-label class="text-sm font-medium">Resume <span class="font-normal text-ink-muted">(optional)</span></label>
                <input id="f-resume" type="file" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" data-resume class="w-full rounded-lg border border-line bg-surface px-3 py-2.5 text-base file:mr-3 file:rounded-md file:border-0 file:bg-brand-soft file:px-3 file:py-1.5 file:font-medium file:text-brand">
                <p class="text-sm"><span data-help class="text-ink-muted">PDF, Word or a clear photo of it, up to 5 MB.</span> <span data-error role="alert" class="text-danger"></span></p>
            </div>

            <details class="rounded-xl border border-line bg-surface">
                <summary class="min-h-12 cursor-pointer px-4 py-3 text-base font-medium">Check your answers before you sign</summary>
                <div data-review class="flex flex-col gap-4 px-4 pb-4"></div>
                <template data-review-step>
                    <section class="flex flex-col gap-2 border-t border-line pt-3">
                        <div class="flex items-center justify-between gap-3"><h2 class="font-semibold"></h2><button type="button" class="px-2 py-1 text-sm font-medium text-brand underline">Change</button></div>
                        <dl class="flex flex-col gap-1.5"></dl>
                    </section>
                </template>
                <template data-review-group><p class="mt-1 text-sm font-medium"></p></template>
                <template data-review-answer><div class="grid grid-cols-[2fr_3fr] gap-3 text-sm"><dt class="text-ink-muted"></dt><dd class="min-w-0 wrap-break-word font-medium"></dd></div></template>
            </details>

            <div data-field="signature" data-required class="flex flex-col gap-2">
                <span data-label class="text-sm font-medium">Your signature</span>
                <p class="text-sm text-ink-muted">By signing I confirm that everything in this form is true. Sign with your finger.</p>
                <canvas data-signature role="img" aria-label="Box to sign in with your finger" class="h-44 w-full touch-none rounded-lg border-2 border-dashed border-line bg-white"></canvas>
                <button type="button" data-clear class="self-start px-1 py-1 text-sm font-medium text-brand underline">Clear and sign again</button>
                <p class="text-sm"><span data-error role="alert" class="text-danger"></span></p>
            </div>

            <div data-field="privacy_consent" data-required data-check="ticked">
                <label class="flex items-start gap-2.5 text-base"><input type="checkbox" name="privacy_consent" value="1" class="mt-1 size-5 shrink-0 accent-brand"> <span data-label>{{ CareerApplicationService::privacyNotice() }}</span></label>
                <p class="text-sm"><span data-error role="alert" class="text-danger"></span></p>
            </div>
        </fieldset>

        <div class="fixed inset-x-0 bottom-0 border-t border-line bg-surface px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
            <p data-problem role="alert" class="mx-auto mb-2 max-w-xl text-sm text-danger empty:hidden"></p>
            <div class="mx-auto flex max-w-xl gap-3">
                <button type="button" data-back class="{{ $button }} border border-line">Back</button>
                <button type="submit" data-next class="{{ $button }} flex-1 bg-brand text-brand-ink" data-send="Send my form" data-sending="Sending…">Next</button>
            </div>
        </div>
    </form>
    @vite(['resources/js/information-form.js'])
</x-portal.layout>
