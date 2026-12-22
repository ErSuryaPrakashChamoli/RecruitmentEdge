---
paths:
  - 'app/Services/InformationSheets/**,app/Models/CandidateInformationSheet.php,app/Filament/Resources/InformationSheets/**,app/Http/Controllers/Portal/InformationSheetController.php,app/Http/Requests/Portal/SubmitInformationSheetRequest.php,app/Http/Middleware/ResolveInformationSheetForm.php,resources/views/portal/form/**,resources/js/information-form.js'
---

# Information Sheets

## A link sent to one person works for 24 hours and closes once the form is in
Owner's requirement (2026-12-20). InformationSheetLinks::VALID_HOURS is the only place for the time. Out of time: page and JSON answer 410, never the recruiter's own form. Form received: the link only says so, and a late answer gets 409 (the same submission_key repeated still gets its 201). Only the recruiter opens it again, with sendAgain() (not filled in yet) or askForChanges() (filled in); both give the same link, so a draft on the candidate's phone is still there. The recruiter's own link (no ?k=) is shared with many people: it has no end, and a second form from the same person arrives as "Check needed".

## A form sent back asks only for the parts the recruiter chose
`changes_requested` holds keys of InformationSheetFields::PARTS; everything outside them stays as it was, whatever the request contains. The form counts as "Changes asked", not as received, until the changes are in or the recruiter keeps it as it is (withdrawChanges()); the first interview waits for that too (InformationFormGate). Corrections write to the candidate only what changed, so what staff typed since is kept. A new question on the form needs: its part in PARTS, its rule in SubmitInformationSheetRequest, tidy(), and answers() (the inverse of tidy(), which fills the form in again).

## The Aadhaar number is asked in India only and shown masked
All 12 digits, required when ClientRegion::isIndia(), checked by the AadhaarNumber rule, kept inside `details_encrypted` only. Screens use InformationSheetFields::aadhaarLabel() (last four digits), an interviewer's none of it (action-tools.md); the whole number comes from the "Show Aadhaar number" action, which is audited. Never put it in the draft on the phone, the session (dontFlash in bootstrap/app.php), a log, an audit value, an email, an export or an AI prompt, and never fill it in again on a form sent back. Forms from before 2026-12-20 have none ("Not given") and still count as received.

## The candidate's own mobile number is verified by a code, once text messages are set up
Owner's requirement (2026-12-20), MobileVerification. Without TWILIO_* keys the form works as before and says nothing of a code. The browser holds an encrypted proof (`mobile_proof`) for one number at one client, the cache only a keyed hash of the code; never write the code to a log, an audit value or a response. When the message cannot be sent, the form still goes through and staff read "not verified by code": a provider that is down must not stop people from applying. `mobile_verified_at` lives in details `personal`; a form sent back asks for a code again only when the number changes.
