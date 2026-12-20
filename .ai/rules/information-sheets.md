---
paths:
  - 'app/Services/InformationSheets/**,app/Models/CandidateInformationSheet.php,app/Filament/Resources/InformationSheets/**,app/Http/Controllers/Portal/InformationSheetController.php,app/Http/Requests/Portal/SubmitInformationSheetRequest.php,app/Http/Middleware/ResolveInformationSheetForm.php,resources/views/portal/form/**,resources/js/information-form.js'
---

# Information Sheets

## The candidate's own mobile number is verified by a code, once text messages are set up
Owner's requirement (2026-12-20), MobileVerification. Without TWILIO_* keys the form works as before and says nothing of a code. The browser holds an encrypted proof (`mobile_proof`) for one number at one client, the cache only a keyed hash of the code; never write the code to a log, an audit value or a response. When the message cannot be sent, the form still goes through and staff read "not verified by code": a provider that is down must not stop people from applying. `mobile_verified_at` lives in details `personal`.
