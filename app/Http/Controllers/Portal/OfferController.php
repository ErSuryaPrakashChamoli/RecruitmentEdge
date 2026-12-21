<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\AnswerOfferRequest;
use App\Models\AuditLog;
use App\Models\Offer;
use App\Services\OfferResponseService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

/**
 * The offer a candidate was emailed (OfferResponseService): read it, take the letter, accept or decline. The signature is
 * the credential, no sign-in is needed; a link that is not ours is a 404. Opening the link changes nothing, because mail
 * scanners open links too: only the form answers.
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
        $expiry = $this->responses->linkExpiry($offer);

        return response()->view('portal.offers.show', [
            'offer' => $offer,
            'position' => $this->responses->position($offer),
            'blocker' => $this->responses->blocker($offer),
            'letterUrl' => $this->responses->letter($offer) !== null
                ? URL::temporarySignedRoute('portal.offers.letter', $expiry, ['offer' => $offer->offer_code])
                : null,
            // Signed with the release that is on the page, so the answer is to these terms and no others.
            'answerUrl' => URL::temporarySignedRoute('portal.offers.answer', $expiry, ['offer' => $offer->offer_code, 'release' => $this->responses->release($offer)]),
        ]);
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
        $accepts = $request->validated('answer') === 'accept';

        try {
            $accepts
                ? $this->responses->accept($offer, $release)
                : $this->responses->decline($offer, $release, $request->validated('comment'));
        } catch (DomainException $e) {
            return redirect()->to($this->responses->link($offer))->withErrors(['answer' => $e->getMessage()]);
        }

        return redirect()->to($this->responses->link($offer))
            ->with('status', $accepts ? 'Thank you. You have accepted the offer.' : 'Thank you for letting us know. You have declined the offer.');
    }

    private function offer(string $code): Offer
    {
        return Offer::query()->where('offer_code', $code)->whereHas('candidateApplication')
            ->with(['candidateApplication.candidate', 'candidateApplication.requisition.designation', 'designation', 'location'])
            ->firstOrFail();
    }
}
