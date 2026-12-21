---
paths:
  - 'app/Services/OfferService.php,app/Services/OfferLetterIssuanceService.php,app/Models/OfferLetterTemplate.php,app/Filament/Resources/Offers/**'
---

# Offers

## Issued offer letters are stored; downloads serve the stored letter
Phase 8.6 (D8.6-010/011): OfferService::moveTo(Released) and releaseRevision() call OfferLetterIssuanceService::issue() inside the release transaction — an immutable offer_letters row (PDF on the local disk, sha256, source, template + template version). Downloads use pdfFor(): the stored letter if its hash matches, else a regenerated one flagged as such (pre-8.6 offers). OfferLetterTemplate content changes record OfferLetterTemplateVersion rows (first change captures the prior content as v1); superseded Word files are kept. A template with offers/letters/versions cannot be deleted (policy + model). Tests releasing offers should Storage::fake('local').

## The candidate answers a released offer through an emailed link
Owner's decision (2026-12-19, D8.10-016). Releasing an offer or a revision emails CandidateOfferLink; OfferResponseService owns the link, the page (portal.offers.*) and the answer, and calls OfferService::moveTo() for the rest. The emailed link is the credential: never show, copy or log it for staff, or an answer no longer proves anything. Since 2026-12-21 staff have a link of their own ("Copy offer link", OfferResponseService::linkForStaff(), audited): it carries `copied=1` inside the signature, reads like the emailed one, and takes an answer only after a code emailed to the candidate (CandidateStepUpService, purpose offer_answer). Never drop that parameter from an address built for a copied link. The answer carries the release number from the signed query string, never from a form field, so a revision released meanwhile is refused. Accept and decline are audited as the candidate with the sha256 of the letter. An answer given on paper is still recorded with "Change Status". New offers are made with OfferService::raise() (create + Initiated in one transaction); create() alone leaves a Draft that the candidate's stage does not follow.
