---
paths:
  - 'app/Livewire/CandidateContact.php,app/Services/RecruiterContact.php,resources/views/livewire/candidate-contact.blade.php,app/Filament/Pages/Profile.php'
---

# Candidate Contact

## Contact icons beside a candidate are App\Livewire\CandidateContact, signed only with My Profile's contact details
Owner's request (2026-12-28): every user contacts candidates from their own phone, WhatsApp and mailbox. The icons are tel:, wa.me and mailto: links, so the account is whatever is signed in on that device; RMS stores no credentials and cannot choose it. Use `<livewire:candidate-contact>` for a new place, never hand-written links. The ready message (RecruiterContact) is signed with employees.contact_mobile / contact_whatsapp / contact_email, saved by the person in My Profile. employees.mobile and email are HR's, may be private, and must never fall back into a message. A click records nothing by itself: the person answers "Did you speak to them?" and RecruitmentActivityService::log() saves it, because calls count for targets and incentives. Messages sent by RMS itself still go through CommunicationService.
