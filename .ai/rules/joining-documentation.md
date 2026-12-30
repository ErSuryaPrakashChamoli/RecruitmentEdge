---
paths:
  - 'app/Services/JoiningSteps.php,app/Enums/JoiningStep.php,app/Services/CandidateOnboardingService.php,app/Services/JoiningVerificationService.php,app/Models/CandidateOnboardingDetail.php,app/Models/CandidateDocument.php,app/Models/CandidateJoining.php,app/Filament/Resources/CandidateJoinings/**,app/Listeners/AskForJoiningDetails.php,app/Console/Commands/RemindCandidatesOfJoiningDetails.php,app/Console/Commands/AlignJoinings.php,app/Services/DocumentSorting.php,app/Services/PdfPages.php,app/Enums/DocumentCategory.php,app/Services/OnboardingSections.php,app/Http/Controllers/Portal/PreboardingController.php,app/Http/Controllers/Portal/DocumentController.php,resources/views/portal/preboarding/**,resources/views/filament/joinings/**'
---

# Joining Documentation

## After an accepted offer the steps come in order, and nobody jumps them
Owner's requirement (2026-12-26): preboarding link sent, joining confirmed, the asset team asked for the assets (compulsory since 2026-12-28), details and documents collected, documents and then details verified by the recruiter, the assets ready, marked as joined with the real date, handed over to HumIQ (without HumIQ: documents completed, onboarding completed). JoiningSteps is the one place that knows the order: CandidateJoiningService::confirm()/markJoined() enforce it, StageTransitionService and the stage dialog read the next step from it. No permission and no pipeline.override passes it. Only a joining HumIQ reports (markJoined(isReported: true)) is recorded as it is. HumiqHandovers refuses a first hand-over before RMS says Joined; one already handed over in the old order may still be sent again. In tests about something else call joiningStepsDone() or assetsReadyFor() (tests/Pest.php).

## Only the button whose turn it is, and the next step in words
Owner's requirement (2026-12-28). The joinings list has a "Next step" column and the joining's pages show JoiningSteps::journey(). Confirm and Mark Joined are hidden, not refused, until it is their turn; what is done seldom sits under "More". A new step belongs in nextFor(), journey(), explain() and beforeJoining() together.

## Handed over to HumIQ, RMS is finished
Owner's requirement (2026-12-28). CandidateJoining::isWithHumiq() ends the journey: no "Mark Documents Completed", "Mark Onboarding Completed", "Convert to Employee" or "Move to next stage", and the stage stays Joined. Those steps are only for an organisation without HumIQ. "Send hand-over to HumIQ again" comes back only while HumiqCorrections::needsSendingAgain() (HumIQ sent it back or asks for a file, the last send failed, or something was verified again since).

## The joining record is what counts, not the stage
Before 2026-12-26 stages could be set by hand ahead of the joining, and every joining step was then refused as a move backward. StageTransitionService::putBackToJoining() brings such an application back (StageCorrected, no CandidateStageChanged, no metric); CandidateJoiningService calls it before each change and joinings:align does it for all.

## One upload place per document, and sorting for what came mixed
Owner's requirement (2026-12-28). Never preselect a document type for a candidate: "Resume" was, and every paper was filed as one. DocumentSorting files an upload under its real type or makes a document per part (cut to its pages where Ghostscript is installed); the original stays with sorted_at and is never verified, counted or shown to the candidate.


## From accepted offer to hand-over: asked by itself, verified by the recruiter
Owner's decision (2026-12-21). AskForJoiningDetails sends the joining-details form as soon as an offer is accepted, once per joining (CandidateJoiningService::createForAcceptedOffer resets what an earlier joining asked for and verified); the recruiter is told only when the candidate could not be emailed. joinings:remind-details reminds, in the client's own morning, every 7 days, every 3 within 21 days of joining, never after the joining date or once access was revoked. Nobody is handed over before every document that goes to HumIQ (HumiqDocuments::types()) and the details are verified: HumiqHandovers::problems() enforces it, "submitted" is no longer a setting. Verify and reject only through JoiningVerificationService. Any change of the details undoes their verification, whoever makes it.

## Rejecting speaks to the candidate
`candidate_documents.rejection_reason` and `candidate_onboarding_details.correction_note` are read by the candidate (email and form); `remarks` never are. Sending documents back opens their form again and emails them while CandidateJoining::mayAskCandidate(): until they join, and after that while HumIQ has the hand-over open (a correction HumIQ asks for always comes after the joining now). openJoining() stays the joining to come; askableJoining() is the wider one. Do not offer "Rejected" as a plain status choice in a form: it would ask nobody for a new copy.

## One documentation status, in two forms
CandidateJoining::documentationStatus() and the whereDocumentation() scope give the same answer from memory and from the database; change both together (a test compares them). It reads documents_status, which settleDocuments() keeps in step with the documents while the person is still to join, so do not work it out from the documents again. "To verify" starts when the candidate submits or when nothing is missing any more (all_in_at, kept by noteWhetherAllIn()), so a candidate who forgets Submit holds nobody up; after a correction note only Submit counts.

## Documents are checked one by one and sent back together
Owner's decision (2026-12-30). A recruiter verifies a document or keeps it to send back (`keepToSendBack()`: `send_back_reason`, status unchanged, nobody told); `sendBack()` then rejects all kept ones and asks once, in one email. Never email per document. `sent_back_at` is when the new copy was asked for: until a newer copy of the same DocumentCategory arrives, `CandidateOnboardingService::awaitedCopies()` holds the form's submit, the verification and Mark Joined. Match a new copy by category, never by DocumentType (the form files a new Photo ID as ID Proof), and never let a document that was already there count as the new copy. The labels of DocumentCategory are the names of the places on the candidate's form: keep the two the same.
