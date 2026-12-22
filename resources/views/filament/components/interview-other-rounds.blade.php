{{--
    The feedback of an application's other rounds, earlier and later, on an interview's page, so its interviewer knows what
    the other interviewers found. $interviews: Collection of App\Models\Interview with their feedback, the earliest first.
--}}
<div class="re-sheet">
    @foreach ($interviews as $other)
        @foreach ($other->feedback as $feedback)
            @include('filament.components.interview-feedback-entry', [
                'feedback' => $feedback,
                'interview' => $other,
                'heading' => \App\Filament\Resources\Interviews\Schemas\InterviewerBriefing::roundHeading($other),
            ])
        @endforeach
    @endforeach
</div>
