---
paths:
  - 'app/Services/Notices/**,app/Http/Middleware/RunLateReminders.php,app/Listeners/Notify*.php,app/Listeners/Concerns/TellsStaff.php,app/Console/Commands/DispatchRecruitmentAlerts.php,app/Services/NotificationDispatchService.php,app/Services/RecruitmentActionCenterService.php,app/Mail/StaffNoticeMail.php'
---

# Notices to staff

## Tell somebody only what they must act on, or what others did to something of theirs
Owner's requirement (2026-12-20): everybody using RMS gets what they need to know, and nothing else. Before adding a notice, name who must act on it or whose record somebody else changed. Nobody is told of what they did themselves, of ordinary stage moves, or of what followed by itself from something already announced: a closed application says one thing, not "rejected", "offer withdrawn" and "interview cancelled" to the same person.

## StaffNotices::tell() sends it, StaffAudience says who
Both end in NotificationDispatchService::alert() (reachability, dedupe, bell and email). tell() writes to each person once, leaves out the actor, and adds the link only for those who may open the record. StaffAudience holds the questions "who may approve this", "who releases this offer", "which manager": do not write that query again in a service. Listeners use the trait TellsStaff and are found automatically; their events carry ids and are sent after commit.

## The bell never waits for a queue worker
Owner's requirement (2026-12-21): notices must really arrive. Until then every bell notice was a queued job, and where no worker ran not one had ever been written, without anybody noticing. Now alert() writes the bell row at once (notifyNow), and listeners with TellsStaff run on the `sync` connection right after the commit; ReportFailedNotice reports a failure and never lets it break the person's work. Only emails are queued. Do not put a notice, or a listener that makes one, back on a worker.

## Reminders go out without the scheduler too
notifications:dispatch-alerts records its run for each client (LateReminders::recordRun()). When the last run is older than 75 minutes, the next panel page anybody of that client opens runs it after the page has been sent (RunLateReminders, off with RUN_LATE_REMINDERS=false, as in phpunit.xml), and holders of settings.manage are told once a day that the server stands still. The scheduler stays the normal way: a client nobody opens gets no reminders otherwise.

## Once, then the daily summary
A situation that lasts is told once, when it begins: the key names the record and the date or stage, never today. DailySummary counts what is still open on working mornings (09:00 to 12:00 in the client's time zone), and only what runs out within days is repeated daily. Decisions that pile up (incentives to approve or pay, targets) are one notice a day.

## What a notice never says
The amount of an offer or an incentive, feedback that was written about a candidate, and, to the person who referred somebody, why they were rejected.

## Feedback is missing when the interview is over and has none
Interview::awaitingFeedback() is the only definition. "Completed without a result" never exists: completing an interview needs its feedback first. The reminder looked for that until 2026-12-20 and so was never sent. For one loaded interview ask isAwaitingFeedback(). Only the interviewer can give it, so the reminder goes to them with a link that opens the form; the recruiter is asked to go after it, or to change the interviewer when that person cannot sign in.

## Email only for what cannot wait
Owner's requirement (2026-12-20): urgent notices, such as approvals, also go by email. Pass alsoByEmail: true to StaffNotices::tell() (or alert()); never send staff a mail of their own beside it. Same words, same link and same key as the bell, so it goes out once. Today: requisitions to approve, salaries to approve and what became of them, offers and revised offers to release, incentives to approve or pay, support access to grant, what HumIQ sends back or did not receive, and interviews changed while they are today or tomorrow (Interview::isSoon()). Everything else, the daily summary included, stays under the bell: a mailbox full of news is not read. The client switches all of them off with notification_email_urgent (Recruitment Configuration). Outside production OutboundGuard decides what leaves.
