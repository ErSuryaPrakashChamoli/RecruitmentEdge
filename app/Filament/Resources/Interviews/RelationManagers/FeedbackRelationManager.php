<?php

namespace App\Filament\Resources\Interviews\RelationManagers;

use App\Enums\FeedbackRecommendation;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Resources\Interviews\Tables\InterviewsTable;
use App\Models\Interview;
use App\Models\InterviewFeedback;
use App\Services\InterviewFeedbackService;
use App\Services\InterviewRatings\InterviewRatingSummary;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Livewire\Attributes\On;

/**
 * Phase 8.3: feedback is submitted and corrected through InterviewFeedbackService — by the assigned
 * interviewer only, locked by the interview decision, never edited or deleted in place.
 */
class FeedbackRelationManager extends RelationManager
{
    use GuardsDomainExceptions;

    protected static string $relationship = 'feedback';

    #[On(InterviewsTable::FEEDBACK_ADDED)]
    public function showAddedFeedback(): void
    {
        $this->interview()->unsetRelation('feedback');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components(InterviewsTable::feedbackSchema($this->interview()));
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('feedback')
            ->columns([
                TextColumn::make('interviewer.first_name')
                    ->label('Interviewer')
                    ->formatStateUsing(fn ($record) => $record->interviewer->fullName()),
                TextColumn::make('score_percent')
                    ->label('Round rating')
                    ->formatStateUsing(fn (string $state): string => InterviewRatingSummary::format((float) $state))
                    ->placeholder('—'),
                TextColumn::make('ratings')
                    ->label('Ratings')
                    ->state(fn (InterviewFeedback $record): string => $record->ratingsSummary() ?? '—')
                    ->wrap(),
                TextColumn::make('recommendation')
                    ->badge()
                    ->formatStateUsing(fn (FeedbackRecommendation $state) => $state->label()),
                TextColumn::make('feedback')
                    ->limit(60),
                TextColumn::make('proposed_net_salary')
                    ->label('Proposed net pay')
                    ->state(fn (InterviewFeedback $record): ?string => $record->proposedPay())
                    ->description(fn (InterviewFeedback $record): ?string => $record->proposed_net_salary !== null ? 'In hand, for reference only' : null)
                    ->placeholder('None proposed')
                    ->visible(fn (): bool => $this->interview()->isFinalRound() && (bool) auth()->user()?->can('viewProposedPay', $this->interview())),
                TextColumn::make('version')
                    ->prefix('v')
                    ->description(fn (InterviewFeedback $record): ?string => $record->correction_reason !== null ? "Corrected: {$record->correction_reason}" : null),
                IconColumn::make('locked_at')
                    ->label('Locked')
                    ->boolean()
                    ->state(fn (InterviewFeedback $record): bool => $record->isLocked()),
            ])
            // Given with "Add Feedback" at the top of the page, which only the interviewer has.
            ->headerActions([])
            ->emptyStateHeading('No feedback yet')
            ->emptyStateDescription(fn (): string => $this->interview()->isInterviewer(auth()->user())
                ? 'Use "Add Feedback" at the top of the page.'
                : "Only the interviewer can give it: {$this->interview()->interviewer?->fullName()}.")
            ->recordActions([
                Action::make('correct')
                    ->label('Correct')
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (InterviewFeedback $record): bool => (bool) auth()->user()?->can('correct', $record))
                    ->fillForm(fn (InterviewFeedback $record): array => ['ratings' => $record->ratings, 'recommendation' => $record->recommendation?->value, 'feedback' => $record->feedback, 'proposed_net_salary' => $record->proposed_net_salary])
                    ->schema(fn (InterviewFeedback $record): array => [
                        ...InterviewsTable::feedbackSchema($this->interview(), $record),
                        Textarea::make('correction_reason')->label('Reason for the correction')->required()->rows(2)->maxLength(255),
                    ])
                    ->modalDescription('Creates a corrected version. The original stays on record and the correction is audited.')
                    ->action(function (InterviewFeedback $record, array $data): void {
                        self::guarded('Feedback could not be corrected', fn () => app(InterviewFeedbackService::class)->correct($record, $data, $data['correction_reason'], auth()->user()));
                        Notification::make()->title('Correction recorded')->success()->send();
                    }),
            ])
            ->toolbarActions([]);
    }

    private function interview(): Interview
    {
        /** @var Interview $interview */
        $interview = $this->getOwnerRecord();

        return $interview;
    }
}
