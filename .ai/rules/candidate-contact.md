---
paths:
  - 'app/Livewire/CandidateContact.php,app/Services/RecruiterContact.php,resources/views/livewire/candidate-contact.blade.php,app/Filament/Pages/Profile.php,app/Enums/ContactApp.php,app/Filament/Support/ContactDetailsFields.php'
---

# Candidate Contact

## Contact icons beside a candidate are App\Livewire\CandidateContact, signed only with My Profile's contact details
Owner's request (2026-12-28): every user contacts candidates from their own phone, WhatsApp and mailbox. The icons are tel:, wa.me and mailto: links, so the account is whatever is signed in on that device; RMS stores no credentials and cannot choose it. Use `<livewire:candidate-contact>` for a new place, never hand-written links. The ready message (RecruiterContact) is signed with employees.contact_mobile / contact_whatsapp / contact_email, saved by the person in My Profile. employees.mobile and email are HR's, may be private, and must never fall back into a message. A click records nothing by itself: the person answers "Did you speak to them?" and RecruitmentActivityService::log() saves it, because calls count for targets and incentives. Messages sent by RMS itself still go through CommunicationService.

## Which app a contact icon opens is each person's setting; the webmail link is a company setting, never code
Owner's request (2026-12-29). ContactApp per channel is kept on employees.contact_call_app / contact_whatsapp_app / contact_email_app, edited in My Profile and behind the gear beside the icons (one set of fields: ContactDetailsFields). Null = the usual app (RecruiterContact::usualApp()), and the usual one is saved as null, so a webmail set up later reaches everyone who chose nothing. Calls default to a QR code (tel: with country code) scanned with the person's mobile; on a mobile browser the phone dials directly. The company webmail (Zimbra today) is the governed setting company_webmail_link with {to}, {subject}, {body}: a new mail server is a changed setting, so never put a mail server's address or name in the code. isWebmailLink() allows http(s) only.

## The ready WhatsApp message and email are settings, never text in the code
Owner's request (2026-12-29): each recruiter writes their own (employees.contact_whatsapp_message / contact_email_message, ContactDetailsFields); null = the company's (settings with the same names, Recruitment Configuration). RecruiterContact::wording() decides, message() fills in. A new placeholder goes in PLACEHOLDERS and in message() together; the field and the settings service refuse unknown ones, so a candidate never reads raw braces. A line whose own detail (mobile, WhatsApp, email) is not saved is dropped.
