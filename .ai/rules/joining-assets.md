---
paths:
  - 'app/Services/JoiningAssetService.php,app/Models/JoiningAssetRequest.php,app/Filament/Resources/JoiningAssetRequests/**,app/Services/Notices/AssetNotices.php,app/Listeners/NotifyAssetTeam*.php,app/Policies/JoiningAssetRequestPolicy.php,app/Filament/Widgets/JoinerAssetsOverview.php,app/Services/CandidateJoiningService.php,app/Filament/Pages/UpcomingJoiners.php,app/Filament/Pages/EmployeeAssets.php,app/Filament/Support/JoinerColumns.php'
---

# Joiner assets

## The asset team sees who joins, where and when, and nothing else
Owner's requirement (2026-12-22): people with assets.prepare (the ready-made "Asset Team" role, key asset_team) get a new joiner's laptop, accounts and ID card ready. They open Joiner Assets, Upcoming Joiners (every accepted offer still to join, asked for or not) and Employee Assets (RMS hires who joined, with what they were given; Leaving / Left list every separated hire): name, position, department and location, HumIQ team, reporting manager, joining date, shift, recruiter, employee ID, official email, the assets and the separation. Never the pay, the candidate's contact details, documents or feedback, on screen or in a notice. Do not give the role joining.confirm or candidates.viewAny to show them more: add the field to these pages instead (JoinerColumns holds the shared columns).

## Photo, team and official email (owner, 2026-12-23)
The photo is the one of the person's last information form, opened through files.private by CandidateInformationSheetPolicy::openPhoto (the asset team, for a joining Expected, Confirmed or Joined), never their other files. What the owner calls a "cluster" is HumIQ's team, chosen on the joining (humiq_position.team, CandidateJoining::humiqChoiceName()); "Team" in these lists means that, the department is its own column. The official email is typed by the asset team on "Assets ready" or later with "Update what was given" (updateHandover(), Ready requests only, nobody told); RMS does not send it to HumIQ. The employee ID is HumIQ's code (HumiqEmployeeLink) or RMS's own employee code. People hired before RMS, and assets given outside it, belong to HumIQ's asset register, not to RMS.

## One request per joining, written only by JoiningAssetService
The recruiter (whoever may update the joining) asks once and may change it; the asset team answers "Assets ready" (with what it gave) or "Not ready yet" (reason and a date). A changed request that was ready goes back to waiting. No-show, dropout, cancellation and a rejected application revoke it inside CandidateJoiningService's own transaction, with a neutral reason, never the internal rejection reason.

## Mark Joined waits for the assets
Owner's decision (2026-12-23, compulsory since 2026-12-28): nobody is marked as joined before the asset team was asked (JoiningSteps::beforeJoining(), which nothing passes), nor until the assets are ready, unless someone with pipeline.override who may update the joining gives a reason. That go-ahead is recorded inside markJoined() under its locks (requisition, application, joining, request), never in a transaction of its own before it. A join HumIQ reports as a fact (holdForAssets: false) is never held.

## Leavers reach the asset team through HireSeparationUpdated
Owner's requirement (2026-12-22, widened 2026-12-23): at separation the asset team is told again, of every person RMS hired, with or without an asset request: a separation raised (RMS or HumIQ) and one withdrawn or not approved (the person stays), both by bell and email, and a last working day HumIQ moved (DATE_CHANGED, "moved from … to …", by bell). With a request the notice lists what was given and links to it; without one it says no assets were handed over through RMS and links to Employee Assets → Leaving. Joiner Assets shows the separation's state, reason and last working day, and a "Leaving" tab; never its remarks, which may hold personal detail. Separations of RMS's own staff (EmployeeSeparation) are not part of this.

## Who is told
JoiningAssetsChanged (ids only, after commit) reaches NotifyAssetTeam. The asset team is told of a new request, a revoked one and a go-ahead by bell and email, of changes and moved joining dates by bell; it is reminded daily from joining_reminder_days before the date, and once when its own date has passed (notifications:dispatch-alerts, joiner_assets). The recruiter and the person who asked hear the answer; "not ready" goes by email only when the date given is after the joining date. CHRO holds assets.prepare through every permission and is left out of the asset team (StaffAudience::assetTeam()).
