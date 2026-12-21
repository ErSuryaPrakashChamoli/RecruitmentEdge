---
paths:
  - 'app/Services/Openings/**,app/Enums/OpeningStep.php,app/Filament/Support/OpeningPlaces.php,app/Services/StageTransitionService.php,app/Services/OfferService.php,app/Services/OfferResponseService.php,app/Services/CandidateJoiningService.php,app/Services/ApplicationAssignmentService.php,app/Services/RequisitionService.php,app/Filament/Resources/RecruitmentRequisitions/**'
---

# Openings

## Never more people than openings, whichever recruiter found them
Owner's requirement (2026-12-20). Several recruiters work on one requisition, so one opening is one place. A candidate takes it up from Selected on and gives it back when they decline, are rejected, drop out, do not join or are put on hold without an offer. An open offer keeps its place while on hold, because it can still be accepted. RequisitionOpenings is the only place that decides it; selecting, reactivating, moving to another requisition, raising, releasing and accepting an offer, and joining each ask it. No override passes it: a manager raises `openings`, through RequisitionService::update(), never below the places taken. Each later step counts only those who have come as far, so on a requisition that was over-booked before the rule the first to get further take the places.

## Lock the requisition first, then count with a locking read
Whoever takes a place calls RequisitionOpenings::lock() before RowLock::fresh($application) and before anything is read in that transaction, then ensurePlace(). Order: requisition, application, interviews/offers/joining. blocker() reads without a lock and is for screens only. Proven by tests/Concurrency/RequisitionOpeningsRaceTest.php.

## Interviews stop only when everybody has joined
While places are taken but not joined, backups may still be interviewed. Once as many have joined as there are openings, no interview is scheduled or booked and everybody is asked to close the requisition; it is never closed by itself.

## Refusals and alerts name nobody
They reach the AI provider through the Copilot and other recruiters' inboxes: numbers and the requisition code only. On screen a recruiter sees the colleague's name and how far the candidate is (OpeningPlaces), the candidate's name only if they may open the application.

## Tests with several selected candidates on one requisition set `openings`
RecruitmentRequisitionFactory picks 1 to 10 at random, so without an explicit number such a test fails now and then.
