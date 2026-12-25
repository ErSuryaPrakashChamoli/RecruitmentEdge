---
paths:
  - 'app/Http/Controllers/**,app/Providers/AppServiceProvider.php,config/filesystems.php'
---

# Controllers Providers

## Private disk is served only through files.private (SEC-88-17)
The `local` disk has serve => false (no storage/{path} route). Its temporary URLs (Filament FileUpload previews) are built by PrivateFileController::registerTemporaryUrls(): a 5-minute signed files.private URL bound to the issuing staff user, checked with EnforceStaffAccess + auth:web + EnsureStaffMfa, and audited as private_file_downloaded. The adapter binds the buildTemporaryUrlsUsing closure to itself, so inside it name the class explicitly — `self::` resolves to the adapter and recurses forever. Tests that Storage::fake('local') must call registerTemporaryUrls() again. One file can belong to several records (an information form's resume is also candidates.resume_path): PrivateFileController serves it when the person may open any of them (OWNERS order, `ability` when not `view`) and audits the open on that record. A resume never carries an `ability` that lets an interviewer open it: the interviewer reads it through files.interview-resume (InterviewResumeController, the same signed user- and tenant-bound link, `view` on the interview, or with `approval` on the salary approval for its approvers since 2026-12-25, audited as masked_resume_opened on that record), which serves only ResumeMasker's copy (pictures of the pages with the phone numbers and email blacked out), made ahead and kept in the tenant's masked-resumes area by MaskedResumes and sent at once; a 202 page that refreshes itself (not sandboxed, so that it may) while the copy is being made, and a 503 note when it cannot be made, never the original.
