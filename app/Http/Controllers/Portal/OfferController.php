<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\AnswerOfferRequest;
use App\Models\AuditLog;
use App\Models\Offer;
use App\Services\CandidateIdentityNormalizer;
use App\Services\OfferResponseService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

/**
 * The offer a candidate was emailed (OfferResponseService): read it, take the letter, accept or decline. The signature is
 * the credential, no sign-in is needed; a link that is not ours is a 404. Opening the link changes nothing, because mail
 * scanners open links too: only the form answers. Opened with a link the recruiter copied, the page asks for an emailed
 * code before it takes an answer.
 */
class OfferController extends Controller
{
    public function __construct(private readonly OfferResponseService $responses) {}

    public function show(Request $request, string $offer): Response
    {
        abort_unless(URL::hasCorrectSignature($request), 404);

        if (! URL::signatureHasNotExpired($request)) {
            return response()->view('portal.offers.closed', status: 410);
        }

        $offer = $this->offer($offer);
        $isCopied = $this->isCopied($request);
        $needsCode = $isCopied && ! $this->responses->isCandidate($offer, $request->session());

        return response()->view('portal.offers.show', [
            'offer' => $offer,
            'position' => $this->responses->position($offer),
            'blocker' => $this->responses->blocker($offer),
            'letterUrl' => $this->responses->letter($offer) !== null ? $this->responses->signed('portal.offers.letter', $offer, $isCopied) : null,
            // Signed with the release that is on the page, so the answer is to these terms and no others.
            'answerUrl' => $needsCode ? null : $this->responses->signed('portal.offers.answer', $offer, $isCopied, ['release' => $this->responses->release($offer)]),
            'codeUrl' => $needsCode ? $this->responses->signed('portal.offers.code', $offer, isCopied: true) : null,
            'checkCodeUrl' => $needsCode ? $this->responses->signed('portal.offers.code.check', $offer, isCopied: true) : null,
            'maskedEmail' => CandidateIdentityNormalizer::maskEmail($offer->candidateApplication->candidate->email),
        ]);
    }

    public function sendCode(Request $request, string $offer): RedirectResponse
    {
        abort_unless($request->hasValidSignature() && $this->isCopied($request), 404);

        $offer = $this->offer($offer);

        try {
            $this->responses->sendCode($offer);
        } catch (DomainException $e) {
            return $this->back($offer, isCopied: true)->withErrors(['code' => $e->getMessage()]);
        }

        return $this->back($offer, isCopied: true)->with('codeSent', true)
            ->with('status', 'We emailed a 6-digit code to '.CandidateIdentityNormalizer::maskEmail($offer->candidateApplication->candidate->email).'. It works for '.config('portal.step_up.code_ttl_minutes').' minutes.');
    }

    public function checkCode(Request $request, string $offer): RedirectResponse
    {
        abort_unless($request->hasValidSignature() && $this->isCopied($request), 404);

        $offer = $this->offer($offer);
        $code = (string) preg_replace('/\D+/', '', (string) $request->string('code'));

        return $this->responses->checkCode($offer, $code, $request->session())
            ? $this->back($offer, isCopied: true)->with('status', 'Thank you. You can answer the offer now.')
            : $this->back($offer, isCopied: true)->with('codeSent', true)->withErrors(['code' => 'That code is not right, or it is no longer valid. Check it, or ask for a new one.']);
    }

    public function letter(Request $request, string $offer): Response
    {
        abort_unless($request->hasValidSignature(), 404);

        $offer = $this->offer($offer);
        $letter = $this->responses->letter($offer);
        $pdf = $letter?->contents();

        abort_if($pdf === null, 404);

        AuditLog::asCandidate($offer->candidateApplication->candidate, fn () => AuditLog::record($offer, 'offer_letter_downloaded', null, ['issued' => true, 'revision' => $letter->revision, 'format' => 'pdf']));

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"offer-letter-{$offer->offer_code}.pdf\"",
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function answer(AnswerOfferRequest $request, string $offer): RedirectResponse
    {
        abort_unless($request->hasValidSignature(), 404);

        $offer = $this->offer($offer);
        // From the signed address only: a field of the form could name another release.
        $release = (int) $request->query('release');
        $isCopied = $this->isCopied($request);
        $accepts = $request->validated('answer') === 'accept';

        if ($isCopied && ! $this->responses->isCandidate($offer, $request->session())) {
            return $this->back($offer, $isCopied)->withErrors(['code' => 'Please confirm that it is you with the emailed code first.']);
        }

        try {
            $accepts
                ? $this->responses->accept($offer, $release, $isCopied)
                : $this->responses->decline($offer, $release, $request->validated('comment'), $isCopied);
        } catch (DomainException $e) {
            return $this->back($offer, $isCopied)->withErrors(['answer' => $e->getMessage()]);
        }

        return $this->back($offer, $isCopied)
            ->with('status', $accepts ? 'Thank you. You have accepted the offer.' : 'Thank you for letting us know. You have declined the offer.');
    }

    /**
     * Whether the link is one that staff copied: from the signed address only, never from a field of a form.
     */
    private function isCopied(Request $request): bool
    {
        return $request->query('copied') !== null;
    }

    private function back(Offer $offer, bool $isCopied): RedirectResponse
    {
        return redirect()->to($this->responses->link($offer, $isCopied));
    }

    private function offer(string $code): Offer
    {
        return Offer::query()->where('offer_code', $code)->whereHas('candidateApplication')
            ->with(['candidateApplication.candidate', 'candidateApplication.requisition.designation', 'designation', 'location'])
            ->firstOrFail();
    }
}
