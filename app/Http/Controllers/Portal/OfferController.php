<?php

namespace App\Http\Controllers\Portal;

use App\Enums\OfferStatus;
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
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;

/**
 * The offer a candidate was emailed (OfferResponseService): read it, take the letter, accept or decline. The signature is
 * the credential, no sign-in is needed; a link that is not ours is a 404. Opening the link changes nothing, because mail
 * scanners open links too: only the form answers. Opened with a link the recruiter copied, the page asks for an emailed
 * code before it takes an answer, or shows the code itself while email is not set up.
 *
 * To accept, the candidate opens the letter on this browser first, ticks that they agree and signs (owner, 2026-12-23);
 * afterwards the page gives them the copy of the letter with their signature.
 */
class OfferController extends Controller
{
    /** The session remembers which issued letter this browser opened. */
    private const string READ = 'offer_letter_read.';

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
        $acceptance = $offer->status === OfferStatus::Accepted ? $this->responses->acceptanceOf($offer) : null;
        $letter = $this->responses->letter($offer);

        if ($letter === null || $acceptance !== null) {
            $this->responses->hurry($offer, $acceptance);
        }

        return response()->view('portal.offers.show', [
            'acceptance' => $acceptance,
            'signedLetterUrl' => $acceptance?->signedLetter() !== null ? $this->responses->signed('portal.offers.signed-letter', $offer, $isCopied) : null,
            'hasReadLetter' => $this->hasReadLetter($request, $offer),
            'consent' => OfferResponseService::CONSENT,
            'offer' => $offer,
            'position' => $this->responses->position($offer),
            'blocker' => $this->responses->blocker($offer),
            'letterUrl' => $letter !== null ? $this->responses->signed('portal.offers.letter', $offer, $isCopied) : null,
            // Signed with the release that is on the page, so the answer is to these terms and no others.
            'answerUrl' => $needsCode ? null : $this->responses->signed('portal.offers.answer', $offer, $isCopied, ['release' => $this->responses->release($offer)]),
            'codeUrl' => $needsCode ? $this->responses->signed('portal.offers.code', $offer, isCopied: true) : null,
            'checkCodeUrl' => $needsCode ? $this->responses->signed('portal.offers.code.check', $offer, isCopied: true) : null,
            'emailsCode' => $needsCode && $this->responses->emailsCode($offer),
            'maskedEmail' => CandidateIdentityNormalizer::maskEmail($offer->candidateApplication->candidate->email),
        ]);
    }

    public function sendCode(Request $request, string $offer): RedirectResponse
    {
        abort_unless($request->hasValidSignature() && $this->isCopied($request), 404);

        $offer = $this->offer($offer);

        try {
            $code = $this->responses->sendCode($offer);
        } catch (DomainException $e) {
            return $this->back($offer, isCopied: true)->withErrors(['code' => $e->getMessage()]);
        }

        if ($code !== null) {
            return $this->back($offer, isCopied: true)->with('codeSent', true)->with('codeOnPage', $code);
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
        $request->session()->put(self::READ.$offer->id, $letter->id);

        // Opened in the browser, to be read before it is signed; its viewer can still save it.
        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"offer-letter-{$offer->offer_code}.pdf\"",
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * The copy of the letter with the candidate's signature in it.
     */
    public function signedLetter(Request $request, string $offer): Response
    {
        abort_unless($request->hasValidSignature(), 404);

        $offer = $this->offer($offer);
        $acceptance = $this->responses->acceptanceOf($offer);
        $pdf = $acceptance?->signedLetter();

        abort_if($pdf === null, 404);

        AuditLog::asCandidate($offer->candidateApplication->candidate, fn () => AuditLog::record($offer, 'offer_letter_downloaded', null, ['signed_by_candidate' => true, 'revision' => $acceptance->revision, 'format' => 'pdf']));

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"signed-offer-letter-{$offer->offer_code}.pdf\"",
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
        $provedBy = $this->responses->proof($isCopied, $request->session());

        if ($isCopied && ! $this->responses->isCandidate($offer, $request->session())) {
            return $this->back($offer, $isCopied)->withErrors(['code' => 'Please confirm that it is you with the code first.']);
        }

        if ($accepts && ! $this->hasReadLetter($request, $offer)) {
            return $this->back($offer, $isCopied)->withErrors(['answer' => 'Please open the offer letter and read it before you sign.']);
        }

        $signature = $accepts ? $request->signatureFile() : null;

        if ($accepts && $signature === null) {
            return $this->back($offer, $isCopied)->withErrors(['signature' => 'Please sign in the box.']);
        }

        try {
            $accepts
                ? $this->responses->accept($offer, $release, (string) $signature, $provedBy, $request->ip(), $request->userAgent())
                : $this->responses->decline($offer, $release, $request->validated('comment'), $provedBy);
        } catch (DomainException $e) {
            return $this->back($offer, $isCopied)->withErrors(['answer' => $e->getMessage()]);
        } finally {
            if ($signature !== null) {
                File::delete($signature);
            }
        }

        return $this->back($offer, $isCopied)
            ->with('status', $accepts ? 'Thank you. You have accepted and signed the offer.' : 'Thank you for letting us know. You have declined the offer.');
    }

    /**
     * Whether this browser opened the letter of the terms in force.
     */
    private function hasReadLetter(Request $request, Offer $offer): bool
    {
        $letter = $this->responses->letter($offer);

        return $letter !== null && $request->session()->get(self::READ.$offer->id) === $letter->id;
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
