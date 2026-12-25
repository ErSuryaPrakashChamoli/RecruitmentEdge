<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\OfferRevisionStatus;
use App\Enums\OfferStatus;
use App\Enums\OpeningStep;
use App\Enums\RejectionCategory;
use App\Mail\CandidateOfferLink;
use App\Models\AuditLog;
use App\Models\Candidate;
use App\Models\CandidateApplication;
use App\Models\CandidatePortalAccount;
use App\Models\Offer;
use App\Models\OfferAcceptance;
use App\Models\OfferLetter;
use App\Models\RecruitmentRejectionReason;
use App\Services\Communication\MailCheckService;
use App\Services\Lifecycle\RowLock;
use App\Services\Metrics\MetricPeriod;
use App\Services\Openings\RequisitionOpenings;
use App\Services\Tenancy\TenantStorage;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * The candidate's own answer to an offer (owner, 2026-12-19; decision D8.10-016). A released offer is emailed as a
 * private signed link; the candidate reads it there and accepts or declines, and OfferService::moveTo() does the rest
 * (stage, joining record, alerts), so nobody marks the answer by hand.
 *
 * - The emailed link is the credential and is never shown to staff: an answer through it counts as the candidate's own.
 * - The recruiter can copy a link of their own to send on, for example on WhatsApp (owner, 2026-12-21). Reading works with
 *   it as it is; an answer also needs a code that is emailed to the candidate, or it would prove nothing. Which of the
 *   two a link is, is part of its signature, so one cannot be turned into the other.
 *   While this install cannot email the candidate, the page shows the code itself (owner, 2026-12-25). That stops by
 *   itself once email is set up, and such an answer is kept as proved by a code on the page, never by an emailed one.
 * - An answer is to the terms the candidate was shown. release() numbers them; a revision released meanwhile is refused.
 * - Who answered, when, from which address and on which letter is audited. An answer given on paper is still recorded by
 *   staff on the offer, under their own name.
 * - To accept, the candidate opens the letter, ticks that they agree to its terms and signs with their finger or mouse
 *   (owner, 2026-12-23). Their signature is kept with the acceptance (OfferAcceptance) and put in their place to sign in
 *   a copy of the letter they read (OfferLetterIssuanceService::makeSignedLetter()).
 */
class OfferResponseService
{
    /**
     * How long the link works for an offer without a last date.
     */
    public const int VALID_DAYS = 30;

    /**
     * What the candidate ticks before they sign; kept with their acceptance as it was worded.
     */
    public const string CONSENT = 'I have read the offer letter and I agree to all the terms and conditions in it. I am ready to go ahead.';

    /**
     * What an answer is proved by (offer_acceptances.proved_by and the audit log).
     */
    public const string BY_LINK = 'emailed link';

    public const string BY_EMAILED_CODE = 'emailed code';

    public const string BY_CODE_ON_PAGE = 'code on the page';

    public function __construct(
        private readonly OfferService $offers,
        private readonly OfferLetterIssuanceService $letters,
        private readonly RequisitionOpenings $openings,
        private readonly CandidateStepUpService $codes,
        private readonly MailCheckService $mail,
    ) {}

    /**
     * Emails the candidate the link to read and answer their released offer.
     *
     * @throws DomainException when there is nothing to answer, or nowhere to send it
     */
    public function sendLink(Offer $offer): void
    {
        $candidate = $this->candidateToAsk($offer);

        Mail::to($candidate->email)->send(new CandidateOfferLink(
            $candidate->full_name,
            $this->link($offer),
            $this->position($offer),
            $offer->offer_expiry?->format('j F Y'),
        ));

        AuditLog::record($offer, 'offer_link_sent', null, ['email' => $candidate->email, 'release' => $this->release($offer)]);
    }

    /**
     * A link for staff to send on themselves. Every look at it is on record.
     *
     * @throws DomainException when there is nothing to answer, or no address the code could go to
     */
    public function linkForStaff(Offer $offer): string
    {
        $this->candidateToAsk($offer);

        AuditLog::record($offer, 'offer_link_copied', null, ['release' => $this->release($offer)]);

        return $this->link($offer, isCopied: true);
    }

    /**
     * @throws DomainException
     */
    private function candidateToAsk(Offer $offer): Candidate
    {
        if ($offer->status !== OfferStatus::Released) {
            throw new DomainException("The offer is {$offer->status->label()}: there is nothing for the candidate to answer.");
        }

        if ($this->hasLapsed($offer)) {
            throw new DomainException('The last date of this offer has passed. Request a revision with a new date first.');
        }

        $candidate = $offer->candidateApplication->candidate;

        if (blank($candidate->email)) {
            throw new DomainException('The candidate has no email address. Add it to their record, then send the link.');
        }

        return $candidate;
    }

    /**
     * The words that go with a copied link on WhatsApp.
     */
    public function message(Offer $offer): string
    {
        return "Hello {$offer->candidateApplication->candidate->full_name}, this is your offer for {$this->position($offer)} at ".Branding::tenantName().'. Please read it and give your answer here: '.$this->link($offer, isCopied: true);
    }

    public function link(Offer $offer, bool $isCopied = false): string
    {
        return $this->signed('portal.offers.show', $offer, $isCopied);
    }

    /**
     * An address of the offer's page, signed for as long as the link works. What belongs to a copied link stays marked.
     *
     * @param  array<string, int>  $parameters
     */
    public function signed(string $route, Offer $offer, bool $isCopied, array $parameters = []): string
    {
        return URL::temporarySignedRoute($route, $this->linkExpiry($offer), [
            'offer' => $offer->offer_code, ...$parameters, ...($isCopied ? ['copied' => 1] : []),
        ]);
    }

    public function linkExpiry(Offer $offer): CarbonImmutable
    {
        return $offer->offer_expiry !== null
            ? CarbonImmutable::parse($offer->offer_expiry->toDateString(), MetricPeriod::timezone())->endOfDay()
            : CarbonImmutable::now()->addDays(self::VALID_DAYS);
    }

    /**
     * Why the candidate cannot answer now, in words for the candidate, or null when they can.
     */
    public function blocker(Offer $offer): ?string
    {
        return match (true) {
            $offer->status === OfferStatus::Accepted => 'You have already accepted this offer.',
            $offer->status === OfferStatus::Rejected => 'This offer was declined.',
            $offer->status !== OfferStatus::Released || $this->hasLapsed($offer) => 'This offer is no longer open. Please contact your recruiter.',
            $offer->candidateApplication->status !== ApplicationStatus::Active => 'This offer cannot be answered right now. Please contact your recruiter.',
            $this->openings->blocker($offer->candidateApplication, OpeningStep::Accepted) !== null => 'This position has been filled in the meantime. Please contact your recruiter.',
            default => null,
        };
    }

    /**
     * Emails the candidate the code that an answer through a copied link needs. While email is not set up, nothing is
     * sent and the code is returned, to be shown on the page.
     *
     * @throws DomainException in words for the candidate
     */
    public function sendCode(Offer $offer): ?string
    {
        if (($blocker = $this->blocker($offer)) !== null) {
            throw new DomainException($blocker);
        }

        $candidate = $offer->candidateApplication->candidate;

        if (blank($candidate->email)) {
            throw new DomainException('We have no email address for you. Please contact your recruiter.');
        }

        if (! $this->emailsCode($offer)) {
            return $this->codes->issueOnPage($candidate);
        }

        $this->codes->issue($candidate, CandidateStepUpService::OFFER_ANSWER);

        return null;
    }

    /**
     * Whether the code goes to the candidate by email, or has to be shown on the page because email is not set up, or
     * because the administrator set a dummy code until it is.
     */
    public function emailsCode(Offer $offer): bool
    {
        return CandidateStepUpService::dummyCode() === null && $this->mail->canReach((string) $offer->candidateApplication->candidate->email);
    }

    /**
     * What an answer given now, in this browser, is proved by.
     */
    public function proof(bool $isCopied, Session $session): string
    {
        return match (true) {
            ! $isCopied => self::BY_LINK,
            $this->codes->wasShownOnPage($session) => self::BY_CODE_ON_PAGE,
            default => self::BY_EMAILED_CODE,
        };
    }

    public function checkCode(Offer $offer, string $code, Session $session): bool
    {
        return $this->codes->verify($offer->candidateApplication->candidate, CandidateStepUpService::OFFER_ANSWER, $code, $session);
    }

    /**
     * Whether the person at this browser proved to be the candidate with the code.
     */
    public function isCandidate(Offer $offer, Session $session): bool
    {
        return $this->codes->isSatisfied($offer->candidateApplication->candidate, CandidateStepUpService::OFFER_ANSWER, $session);
    }

    /**
     * Which release of the offer is in force: the first is 1, every released revision counts on.
     */
    public function release(Offer $offer): int
    {
        return $offer->statusHistory()->where('to_status', OfferStatus::Released->value)->count();
    }

    /**
     * The issued letter of the terms in force, or null while it is being made or could not be made. Never the letter of
     * an earlier release.
     */
    public function letter(Offer $offer): ?OfferLetter
    {
        $revision = (int) ($offer->revisions()->where('status', OfferRevisionStatus::Released->value)->max('revision') ?? 1);
        $letter = $this->letters->latestFor($offer);

        return $letter !== null && (int) $letter->revision === $revision ? $letter : null;
    }

    /**
     * Where the candidate waits for their letter or their signed copy: has it made after the page where no worker would.
     */
    public function hurry(Offer $offer, ?OfferAcceptance $acceptance): void
    {
        if (($pending = $this->letters->pendingConversionFor($offer)) !== null) {
            $this->letters->hurry($pending);
        }

        if ($acceptance !== null) {
            $this->letters->hurrySigning($acceptance);
        }
    }

    public function position(Offer $offer): string
    {
        return $offer->designation?->name ?? $offer->candidateApplication->requisition?->designation?->name ?? 'your new role';
    }

    /**
     * The candidate accepts the letter they read and signs it.
     *
     * @param  string  $signature  the file of the picture they drew
     *
     * @throws DomainException in words for the candidate
     */
    public function accept(Offer $offer, int $release, string $signature, string $provedBy = self::BY_LINK, ?string $ipAddress = null, ?string $userAgent = null): void
    {
        $picture = $this->signaturePicture($signature);
        $path = TenantStorage::path(OfferAcceptance::DIRECTORY)."/{$offer->id}/".Str::uuid().'.png';
        $acceptance = null;

        Storage::disk('local')->put($path, $picture);

        try {
            $this->answer($offer, $release, $provedBy, 'offer_accepted_by_candidate', function () use ($offer, $path, $picture, $provedBy, $ipAddress, $userAgent, &$acceptance): void {
                // The letter of the terms in force, once the offer may still be answered: the one the candidate read.
                $letter = $this->letter($offer)
                    ?? throw new DomainException('Your offer letter is still being prepared. Please open this page again in a few minutes, then sign it.');

                $this->offers->moveTo($offer, OfferStatus::Accepted, remarks: 'Accepted and signed by the candidate through the offer link');

                $acceptance = OfferAcceptance::query()->create([
                    'offer_id' => $offer->id,
                    'offer_letter_id' => $letter->id,
                    'revision' => $letter->revision,
                    'consent' => self::CONSENT,
                    'signature_path' => $path,
                    'signature_sha256' => hash('sha256', $picture),
                    'proved_by' => $provedBy,
                    'ip_address' => $ipAddress,
                    'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 500) : null,
                    'signed_at' => now(),
                    'signed_letter_status' => OfferAcceptance::PENDING,
                ]);

                if (self::isWord($letter)) {
                    $this->letters->signSoon($acceptance->id);
                }
            }, ['signature_sha256' => hash('sha256', $picture)]);
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);

            throw $e;
        }

        // A DomPDF letter is signed at once, so the candidate can take it with them; should that fail, it is tried again later.
        if ($acceptance instanceof OfferAcceptance && ! self::isWord($acceptance->letter)) {
            rescue(fn () => $this->letters->makeSignedLetter($acceptance), fn () => $this->letters->signSoon($acceptance->id));
        }
    }

    /**
     * The candidate's acceptance of the terms in force, once they have signed it.
     */
    public function acceptanceOf(Offer $offer): ?OfferAcceptance
    {
        return OfferAcceptance::query()->where('offer_id', $offer->id)->latest('id')->first();
    }

    /**
     * A Word letter is signed on the documents queue, as it is converted to PDF there.
     */
    private static function isWord(OfferLetter $letter): bool
    {
        return str_ends_with((string) $letter->signable_path, '.docx');
    }

    /**
     * @throws DomainException in words for the candidate
     */
    private function signaturePicture(string $file): string
    {
        try {
            return SignaturePicture::prepare($file);
        } catch (DomainException) {
            throw new DomainException('Please sign in the box, then send it again.');
        }
    }

    /**
     * @throws DomainException in words for the candidate
     */
    public function decline(Offer $offer, int $release, ?string $comment = null, string $provedBy = self::BY_LINK): void
    {
        $reason = $this->declineReason();

        if ($reason === null) {
            throw new DomainException('Your answer could not be saved. Please tell your recruiter.');
        }

        $remarks = 'Declined by the candidate through the offer link'.(filled($comment) ? ': '.trim($comment) : '');

        $this->answer($offer, $release, $provedBy, 'offer_declined_by_candidate', fn () => $this->offers->moveTo($offer, OfferStatus::Rejected, remarks: $remarks, rejectionReason: $reason));
    }

    /**
     * Decided on the latest committed offer, under the same locks and in the same order as OfferService::moveTo().
     *
     * @param  array<string, string>  $audited  more for the audit log
     */
    private function answer(Offer $offer, int $release, string $provedBy, string $action, Closure $move, array $audited = []): void
    {
        $application = $offer->candidateApplication;

        DB::transaction(function () use ($offer, $application, $release, $provedBy, $action, $move, $audited): void {
            $this->openings->lock($application->requisition_id);
            RowLock::fresh($application);
            RowLock::fresh($offer);

            if (($blocker = $this->blocker($offer)) !== null) {
                throw new DomainException($blocker);
            }

            if ($this->release($offer) !== $release) {
                throw new DomainException('This offer was changed after you opened it. Please read it again before you answer.');
            }

            AuditLog::asCandidate($this->candidateActor($offer->candidateApplication), function () use ($offer, $release, $provedBy, $action, $move, $audited): void {
                $move();

                AuditLog::record($offer, $action, null, ['release' => $release, 'proved_by' => $provedBy, 'letter_sha256' => $this->letter($offer)?->sha256, ...$audited]);
            });
        });
    }

    private function candidateActor(CandidateApplication $application): CandidatePortalAccount|Candidate
    {
        return CandidatePortalAccount::query()->where('candidate_id', $application->candidate_id)->first() ?? $application->candidate;
    }

    /**
     * The reason a declined offer is filed under: the client's oldest active Offer reason ("Offer Rejected" as
     * delivered), or any active one when they have none.
     */
    private function declineReason(): ?RecruitmentRejectionReason
    {
        $reasons = RecruitmentRejectionReason::query()->where('is_active', true)->orderBy('id')->get();

        return $reasons->firstWhere('category', RejectionCategory::Offer) ?? $reasons->first();
    }

    private function hasLapsed(Offer $offer): bool
    {
        return $offer->offer_expiry !== null && $offer->offer_expiry->toDateString() < MetricPeriod::now()->toDateString();
    }
}
