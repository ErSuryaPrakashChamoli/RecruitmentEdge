<?php

namespace App\Filament\Resources\InterviewScorecards\Pages;

use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Resources\InterviewScorecards\InterviewScorecardResource;
use App\Services\InterviewRatings\InterviewRatingService;
use App\Services\RecruitmentSettingService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

class ListInterviewScorecards extends ListRecords
{
    use GuardsDomainExceptions;

    protected static string $resource = InterviewScorecardResource::class;

    protected static ?string $title = 'Interview Ratings';

    protected function getHeaderActions(): array
    {
        return [
            $this->passMarkAction(),
            CreateAction::make(),
        ];
    }

    private function passMarkAction(): Action
    {
        return Action::make('passMark')
            ->label('Set pass mark')
            ->icon('heroicon-o-flag')
            ->color('gray')
            ->visible(fn (): bool => (bool) auth()->user()?->can('settings.manage'))
            ->modalWidth(Width::Large)
            ->modalDescription('Applies at once to every candidate who has not been selected yet. Below it, a round cannot be completed as Selected, no further round can be scheduled and the candidate cannot move ahead or be selected, unless someone with override permission allows it with a written reason.')
            ->fillForm(fn (): array => ['interview_pass_percent' => app(InterviewRatingService::class)->passPercent()])
            ->schema([
                TextInput::make('interview_pass_percent')
                    ->label('Interview rating needed to go ahead')
                    ->helperText('0 = no pass mark.')
                    ->integer()
                    ->minValue(0)
                    ->maxValue(100)
                    ->suffix('%')
                    ->required(),
                Textarea::make('reason')
                    ->rows(2)
                    ->required()
                    ->maxLength(1000),
            ])
            ->action(function (array $data): void {
                self::guarded('Pass mark not changed', fn () => app(RecruitmentSettingService::class)->update(
                    auth()->user(),
                    ['interview_pass_percent' => $data['interview_pass_percent']],
                    $data['reason'],
                ));

                Notification::make()->title('Pass mark saved')->success()->send();
            });
    }
}
