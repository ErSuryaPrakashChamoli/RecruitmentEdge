<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\Platform\SelfServiceSignupService;
use App\Services\Platform\SignupRefused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Self-service sign-up (platform level: there is no tenant yet). Every rule — plan, trial, limits,
 * provisioning — is SelfServiceSignupService's; this only validates the form and answers. Not
 * found while sign-up is switched off.
 */
class SignupController extends Controller
{
    public function __construct(private readonly SelfServiceSignupService $signups) {}

    public function create(): View
    {
        abort_unless(SelfServiceSignupService::isEnabled(), 404);

        return view('signup.create', [
            'trialDays' => (int) config('platform.signup.trial_days'),
            'termsUrl' => config('platform.signup.terms_url'),
            'countries' => SelfServiceSignupService::countries(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(SelfServiceSignupService::isEnabled(), 404);

        // A field people never see: a filled one is a bot, answered exactly like a real sign-up.
        if (filled($request->input('website'))) {
            return $this->redirectToSent((string) $request->input('email'));
        }

        $request->merge(['slug' => Str::lower(trim((string) $request->input('slug'))) ?: Str::slug((string) $request->input('company'))]);

        $validated = $request->validate([
            'company' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', 'min:3', 'max:63', 'regex:/^[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])$/'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'country' => ['nullable', Rule::in(array_keys(SelfServiceSignupService::countries()))],
            'terms' => [filled(config('platform.signup.terms_url')) ? 'accepted' : 'nullable'],
        ], [
            'slug.regex' => 'Use 3–63 lower-case letters, digits and hyphens, starting and ending with a letter or digit.',
            'country.in' => 'Please choose a country from the list.',
            'terms.accepted' => 'Please accept the terms to continue.',
        ]);

        try {
            $this->signups->signUp([
                'company' => $validated['company'],
                'slug' => $validated['slug'],
                'name' => $validated['name'],
                'email' => $validated['email'],
                'country' => $validated['country'] ?? null,
            ]);
        } catch (SignupRefused $e) {
            return back()->withInput($request->except('website'))->withErrors(['signup' => $e->getMessage()]);
        }

        return $this->redirectToSent($validated['email']);
    }

    public function sent(Request $request): View
    {
        abort_unless(SelfServiceSignupService::isEnabled(), 404);

        return view('signup.sent', ['email' => $request->session()->get('signup.email')]);
    }

    private function redirectToSent(string $email): RedirectResponse
    {
        return redirect()->route('signup.sent')->with('signup.email', $email);
    }
}
