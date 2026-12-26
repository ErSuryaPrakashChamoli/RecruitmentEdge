---
paths:
  - 'app/Services/SalaryApprovals/**,app/Models/SalaryApproval*.php,app/Enums/SalaryApprov*.php,app/Policies/SalaryApprovalPolicy.php,app/Listeners/NotifySalaryApprovalTeam.php,app/Services/OfferService.php,app/Filament/Resources/SalaryApprovals/**,app/Filament/Resources/Offers/**,app/Filament/Pages/SalaryApprovalLevelsPage.php,app/Filament/Support/SalaryApprovalTrail.php'
---

# Salary approvals

## A salary is approved before it is offered, level by level
Owner's requirement (2026-12-21). The client's administrator sets the levels, who decides at each and their order (Salary Approval Levels, SalaryApprovalLevels). The recruiter sends the whole salary: breakup, company contributions and every statutory item. Each level may change it before approving. After the last one the recruiter releases the offer with exactly that salary. Without a level, offers work as before and need offers.release; never invent a default level.

## Who does what in the code
SalaryApprovals answers "is it approved" and holds the request; OfferService asks it before an offer leaves Draft, before the pay changes and before a revision is released, so no other entry point needs a check of its own. SalaryApprovalService takes the decisions. OfferService::propose() makes an offer and sends its salary, sendForApproval() sends it again, sendOut() releases it. The offer stays a Draft and the candidate at Selected until then.

## An approved salary goes out frozen
moveTo(Released) works the breakup out again only when no approved request holds the salary. Never settle an approved one again: a structure or a statutory rule may have changed since. While the salary is with the approvers, updateTerms() lets the rest of the offer change and refuses anything that leads to other amounts. Once it is approved nothing on the offer changes until the release, for anybody (owner, 2026-12-25; Offer::isLockedByApproval()): the form is read-only and updateTerms() refuses. A change starts with takeBack(), and then the salary needs approval again. That is why sendForApproval() refuses an offer whose letter still has blanks.

## Approving is no permission
Who approves is what the administrator chose (people, a role, the recruiter's manager or the one above, the interviewer of the final round), read live; the levels of a request already sent stay. "The final round" is the highest round held (completed or with feedback, never cancelled or missed): the Final round where there was one, since nobody knows beforehand how many rounds there will be (owner, 2026-12-22). A role level asks everybody with the role, never only the one who interviewed. Nobody decides on a salary they sent themselves, and a level where nobody else can decide refuses the request when it is sent. An approver reads the requests that came to them without offers.manage or compensation.view, and nothing else of the offer: what they read of the candidate is on the request itself (see below).

## A decision names the step that was on the screen
approve() and sendBack() take the SalaryApprovalStep, not the request: somebody at two levels, or with an old page open, must not agree to figures they have not seen.

## Another salary on a released offer goes the same way
requestRevision() gives a revision that changes the pay the status AwaitingApproval; its terms may change only then, by the approvers. A revision of dates or the letter needs no approval.

## Amounts stay on the request
Notices, audit rows and the reasons the Copilot reads carry neither an amount, nor remarks, nor the name of a level. The remarks of approvers are read on the request itself.

## An experienced candidate's salary goes with a supporting document, and the approver reads the candidate on the request
Owner's requirement (2026-12-25; confirmed 2026-12-26: none for a fresher). A candidate who has worked before (the latest information form's is_fresher, else total_experience or current_salary on the record: SalaryProofs::hasWorkedBefore()), a consultant too, has their salary sent only with a supporting document: DocumentType::payProofs() (salary slip, bank statement, offer letter of the last employer, other supporting document), a candidate document with a file that was not rejected. SalaryApprovals::open() refuses without one (after the "nobody else can approve" check), so revisions need it too. The recruiter adds them on the new offer form and in "Send salary for approval" (SalaryProofFields: storeFiles(false), so a refused send keeps the chosen files), stored by OfferService::sendForApproval() through SalaryProofs::attach() inside its transaction (afterRollBack removes the files), or on the candidate's Documents tab. While the salary waits for approval the recruiter adds more with "Add supporting documents" (OfferService::addSalaryProofs(), SalaryApprovalPolicy::addProofs()). They never go to HumIQ (HumiqDocuments::NEVER_HANDED_OVER). The request's page (SalaryApprovalBriefing) shows what the candidate brings, earns and expects, the proofs with links, every round's feedback with the proposed pay, and the information form, masked as for an interviewer unless the approver may view() the form; the resume opens as the masked copy (files.interview-resume with `approval`) unless they may view the candidate. Whoever may read the request opens these through SalaryApprovals::readsSalaryOfCandidate()/readsSalaryOfApplication(): CandidateDocumentPolicy::view() (pay proofs only), CandidateInformationSheetPolicy::openFiles(), InterviewPolicy::viewProposedPay(). Never widen CandidatePolicy or the sheet's view() for them.
