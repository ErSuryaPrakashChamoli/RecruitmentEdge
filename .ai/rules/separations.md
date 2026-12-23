---
paths:
  - 'app/Services/HireSeparationService.php,app/Services/Notices/SeparationNotices.php,app/Services/Integrations/Humiq/HumiqSeparations.php,app/Models/HireSeparation.php,app/Policies/HireSeparationPolicy.php,app/Enums/HireSeparation*.php,app/Filament/Resources/HireSeparations/**,app/Services/IncentiveAttritionService.php'
---

# Separations of hires

## One record per exit, written only by HireSeparationService (owner, 2026-12-22)
A person who joined (joining Joined, actual_doj set) and has left gets a hire_separations row, raised in RMS (separations.raise, for a hire the user can see: CandidateApplication::isVisibleTo, so the recruiter line and the requisition's named hiring manager line) or in HumIQ (employee.separation_* webhooks through HumiqSeparations). At most one live separation per joining (Rejected and Withdrawn are not live). The last working day raised in RMS lies between the joining day and today; HumIQ's dates are taken as HumIQ gives them. RMS withdraws only its own, and only while HumIQ has not acted (Recorded, AwaitingHumiq); after that the exit is HumIQ's, withdrawn there.

## The alert is the owner's rule: 10 days, a calendar month
HireSeparationAlert::for(): up to 10 days between the joining day and the last working day is High, before the same date a month later (addMonthNoOverflow) Medium, else Normal. Worked out again whenever HumIQ moves the last working day. Only a High alert also goes by email; Medium and Normal stay under the bell with their priority.

## Who is told: SeparationNotices, never the remarks
Raised or withdrawn: the recruiter and the named hiring manager always (so each hears what the other raised), plus the management chains of both and the people above and below whoever raised it, filtered to those who may open the separation. HumIQ's later answers (approved, not approved, not received, employment closed) go to whoever raised it, the recruiter and the hiring manager. The remarks go to HumIQ's HR only (hidden on the model, never in a notice).

## HumIQ approves and closes; RMS never closes an employment itself
separation.raised goes to HumIQ only when HumIQ has the employee (HumiqEmployeeLink not NotJoined); otherwise the separation is only Recorded. HumIQ's HR approves it there (exit opened with no notice, sign-in ended, clearance and the full and final follow) or turns it down. A refusal of the event (synchronous 4xx, or handover.rejected naming it) marks it Rejected with "HumIQ did not take it", so it may be raised again. A webhook about an exit RMS holds nothing for is a no-op ('unknown_exit'), never a failed webhook.

## Every separation change re-applies the hire's incentive clauses (owner, 2026-12-22)
Each HireSeparationService write calls IncentiveAttritionService::syncApplication() inside its own transaction (application lock first, then the incentive rows). It applies only to a confirmed separation (Recorded, InProgress, Completed); while AwaitingHumiq the incentive is held instead (no approve, payable or pay). Figures are reconciled, never appended: each separation's Recovery adjustments are brought to the rule's share of what the incentive is worth without them, so a withdrawn or turned-down separation (or a last day moved past the clause) gives back exactly what it took. Rules for the clauses themselves: recruitment-incentive-rules.md.
