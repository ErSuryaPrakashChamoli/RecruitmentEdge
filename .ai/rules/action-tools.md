---
paths:
  - 'app/Services/InterviewService.php,app/Filament/Resources/Interviews/**,app/Filament/Pages/InterviewWorkspace.php,app/Services/AI/Tools/ActionTools/ScheduleInterviewTool.php'
---

# Action Tools

## All interview scheduling goes through InterviewService::schedule()
Every creation path (Create page, Candidate 360 action, Interviews relation manager, Interview Calendar, AI ScheduleInterviewTool) must call InterviewService::schedule(): it creates the interview, advances the application to Interview Scheduled via StageTransitionService only when the current stage is earlier (forward-only, never throws for later stages), and notifies both interviewer and recruiter. It refuses non-Active applications. Reschedule (→ Rescheduled) and Hold (remarks required) also go through the service; InterviewStatus::unconfirmed() = Scheduled + Rescheduled and is what reminders/Action Center should use.

## The first interview waits for the candidate's information form, once
Owner's requirement (2026-12-19): the candidate's filled-in information form must be received before their first interview is scheduled; until then they also cannot move into the interview stages. It is asked for once. Later rounds, a round booked again after a cancellation or no-show, and candidates already being interviewed never wait for it. App\Services\InformationSheets\InformationFormGate is the only place that decides it (isMissing/blocker/ensureNotMissing); InterviewService::schedule(), InterviewSchedulingService::invite()/book() and StageTransitionService (advance, moveToStage, not transitionTo) enforce it. Not even pipeline.override passes it. One received form covers all of a candidate's applications; one held as "Check needed", or sent back for changes, does not count yet. On screen use FormBeforeInterview::then() for a schedule action (the button sends the form while it is missing; the Livewire component needs the SharesInformationForm trait) and FormBeforeInterview::notice() elsewhere. Blocker texts name nobody: the Copilot passes them to the AI provider. Tests about something else call informationFormsReceived() (tests/Pest.php).
