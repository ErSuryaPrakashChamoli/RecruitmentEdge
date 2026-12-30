<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\UploadDocumentRequest;
use App\Models\CandidateOnboardingDetail;
use App\Models\CandidatePortalAccount;
use App\Services\CandidateOnboardingService;
use App\Services\CandidatePortalService;
use App\Services\Metrics\MetricPeriod;
use App\Services\OnboardingSections;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The preboarding form: one page per section, saved as the candidate goes, and an overview that says what is still
 * needed and takes the documents. Reachable only by a signed-in candidate who was asked for their details; everything
 * is read and written through their own account. Identity numbers already given are never shown back in full.
 */
class PreboardingController extends Controller
{
    /** Pages in order; the emergency contacts are filled with the family. */
    private const array PAGES = [
        'personal' => ['personal'],
        'address' => ['address'],
        'family' => ['family', 'emergency_contact'],
        'education' => ['education'],
        'previous_employment' => ['previous_employment'],
        'statutory' => ['statutory'],
    ];

    public function __construct(private readonly CandidateOnboardingService $onboarding) {}

    public function show(Request $request, CandidatePortalService $portal): View
    {
        $account = $this->account($request);
        $detail = $this->detail($account);
        $required = $this->onboarding->requiredSections();
        $missing = $this->onboarding->missing($account->candidate, $required);
        $places = $this->onboarding->documentPlaces($account->candidate);

        return view('portal.preboarding.show', [
            'open' => $this->onboarding->isOpenFor($account),
            'submittedAt' => $detail->submitted_at?->setTimezone(MetricPeriod::timezone()),
            'joining' => $this->onboarding->askableJoining((int) $account->candidate_id),
            'pages' => collect(self::PAGES)->map(fn (array $sections): array => [
                'label' => implode(' and ', array_map(fn (string $section): string => $section === $sections[0] ? OnboardingSections::labels()[$section] : lcfirst(OnboardingSections::labels()[$section]), $sections)),
                'missing' => collect($sections)->flatMap(fn (string $section): array => $missing[$section] ?? [])->all(),
                'required' => array_intersect($sections, $required) !== [],
            ])->all(),
            'corrections' => $this->onboarding->corrections($account->candidate),
            'missingDocuments' => $missing[OnboardingSections::DOCUMENTS] ?? [],
            'documents' => $portal->documentsFor($account),
            'places' => $places,
            'maxKilobytes' => UploadDocumentRequest::MAX_KILOBYTES,
            'complete' => $missing === [] && ! in_array(true, array_column($places, 'again'), true),
        ]);
    }

    public function edit(Request $request, string $section): View|RedirectResponse
    {
        $account = $this->account($request);
        $details = $this->detail($account)->details();
        abort_unless(isset(self::PAGES[$section]), 404);

        if (! $this->onboarding->isOpenFor($account)) {
            return redirect()->route('portal.preboarding.show');
        }

        return view('portal.preboarding.section', [
            'page' => $section,
            'sections' => self::PAGES[$section],
            'details' => [...$details, 'is_fresher' => OnboardingSections::isFresher($account->candidate, $details)],
            'rows' => max(1, min(OnboardingSections::MAX_ROWS, $request->integer('rows', 1))),
            'position' => array_search($section, array_keys(self::PAGES), true) + 1,
            'of' => count(self::PAGES),
        ]);
    }

    public function update(Request $request, string $section): RedirectResponse
    {
        $account = $this->account($request);
        $before = $this->detail($account)->details();
        abort_unless(isset(self::PAGES[$section]), 404);

        $details = array_map(fn (mixed $value): array => (array) $value, $request->only(self::PAGES[$section]));

        if ($section === 'address' && $request->boolean('same_address')) {
            $details['address']['permanent'] = $details['address']['current'] ?? [];
        }

        if ($section === 'previous_employment') {
            $details += ['previous_employment' => [], 'is_fresher' => $request->boolean('is_fresher')];
        }

        if ($section === 'statutory') {
            // Shown only by its last characters: left empty, what is there stays.
            $details['statutory'] = [...(array) ($before['statutory'] ?? []), ...array_filter($details['statutory'] ?? [], filled(...))];
        }

        try {
            $this->onboarding->save($account->candidate, $details, $account);
        } catch (DomainException $e) {
            return redirect()->route('portal.preboarding.show')->withErrors(['preboarding' => $e->getMessage()]);
        }

        if ($request->filled('add')) {
            $rows = count($this->detail($account)->details()[$request->string('add')->toString()] ?? []) + 1;

            return redirect()->route('portal.preboarding.edit', [$section, 'rows' => $rows])->with('status', 'Saved. Add the next one below.');
        }

        $next = array_keys(self::PAGES)[array_search($section, array_keys(self::PAGES), true) + 1] ?? null;

        return ($next !== null && $request->filled('continue') ? redirect()->route('portal.preboarding.edit', $next) : redirect()->route('portal.preboarding.show'))->with('status', 'Saved.');
    }

    public function submit(Request $request): RedirectResponse
    {
        $account = $this->account($request);
        $this->detail($account);

        try {
            $this->onboarding->submit($account);
        } catch (DomainException $e) {
            return redirect()->route('portal.preboarding.show')->withErrors(['preboarding' => $e->getMessage()]);
        }

        return redirect()->route('portal.preboarding.show')->with('status', 'Thank you. Your details are with the HR team.');
    }

    private function account(Request $request): CandidatePortalAccount
    {
        return $request->user('candidate');
    }

    /**
     * Their own record, or a 404 for a candidate nobody asked.
     */
    private function detail(CandidatePortalAccount $account): CandidateOnboardingDetail
    {
        $detail = $this->onboarding->of($account->candidate);
        abort_if($detail->requested_at === null, 404);

        return $detail;
    }
}
