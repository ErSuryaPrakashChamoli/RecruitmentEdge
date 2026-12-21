{{--
    The code texted to the candidate's own number (MobileVerification, information-form.js). Not a question of its own: the
    mobile number above it is not complete without.
--}}
@php
    $link = array_filter(['code' => $form->recruiter->form_code, 'k' => $sheet !== null ? request()->query('k') : null]);
    $verified = $sheet !== null && $form->mobileVerifiedAt((string) $sheet->mobile) !== null;
@endphp
<div data-mobile-code data-send="{{ route('portal.form.mobile-code', $link) }}" data-check="{{ route('portal.form.mobile-code.check', $link) }}"
    data-verified="{{ $verified ? $sheet->mobile : '' }}" data-message="{{ \App\Services\InformationSheets\MobileVerification::MESSAGE }}" class="-mt-2 flex flex-col gap-2">
    <input type="hidden" name="mobile_proof" value="">
    <button type="button" data-send-code class="min-h-11 self-start rounded-lg border border-brand px-4 py-2 text-base font-semibold text-brand disabled:opacity-50">Send code</button>
    <div data-code-box hidden class="flex flex-col gap-1.5">
        <label for="f-mobile-code" class="text-sm font-medium">Code from the text message</label>
        <div class="flex gap-2">
            <input id="f-mobile-code" data-code type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="6 digits"
                class="w-36 rounded-lg border border-line bg-surface px-3 py-3 text-base tracking-widest text-ink placeholder:tracking-normal placeholder:text-ink-muted focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30">
            <button type="button" data-check-code class="min-h-11 rounded-lg bg-brand px-4 py-2 text-base font-semibold text-brand-ink disabled:opacity-50">Verify</button>
        </div>
    </div>
    <p data-code-status role="status" class="text-sm text-ink-muted empty:hidden data-done:font-medium data-done:text-success data-wrong:text-danger"></p>
</div>
