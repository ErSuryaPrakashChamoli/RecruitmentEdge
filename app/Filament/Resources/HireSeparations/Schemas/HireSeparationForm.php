<?php

namespace App\Filament\Resources\HireSeparations\Schemas;

use App\Enums\JoiningStatus;
use App\Enums\SeparationReason;
use App\Models\CandidateApplication;
use App\Models\CandidateJoining;
use App\Models\HireSeparation;
use App\Models\User;
use App\Services\Metrics\MetricPeriod;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Schema;

/**
 * Raising a separation: who left (a joined hire the person can see, without a separation yet), their last working
 * day, why, and remarks for HumIQ's HR. HireSeparationService checks it all again.
 */
class HireSeparationForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('candidate_joining_id')
                ->label('Who left')
                ->options(fn (): array => self::joinedHires())
                ->searchable()
                ->required()
                ->helperText('People who joined and whose recruiter or hiring manager is in your line.'),
            ...self::fields(),
        ]);
    }

    /**
     * The fields of a separation, shared by this form and the joining's "Raise separation".
     *
     * @return list<DatePicker|Select|Textarea>
     */
    public static function fields(): array
    {
        return [
            DatePicker::make('last_working_day')
                ->label('Last working day')
                ->required()
                ->maxDate(fn (): string => MetricPeriod::now()->toDateString())
                ->helperText('The person has left: today or an earlier day.'),
            Select::make('reason')
                ->label('Reason')
                ->options(SeparationReason::options())
                ->required(),
            Textarea::make('remarks')
                ->label('Remarks for HumIQ\'s HR')
                ->rows(3)
                ->maxLength(1000)
                ->helperText('Optional. Goes to HumIQ with the separation; never into notices, reports or AI.'),
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function joinedHires(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        return CandidateJoining::query()
            ->with(['candidateApplication.candidate', 'candidateApplication.requisition'])
            ->where('status', JoiningStatus::Joined->value)
            ->whereIn('candidate_application_id', CandidateApplication::query()->visibleTo($user)->select('candidate_applications.id'))
            ->whereNotIn('id', HireSeparation::query()->live()->select('candidate_joining_id'))
            ->orderByDesc('actual_doj')
            ->limit(500)
            ->get()
            ->mapWithKeys(fn (CandidateJoining $joining): array => [$joining->id => $joining->candidateApplication->candidate->full_name
                .' · '.($joining->candidateApplication->requisition?->code ?? '—')
                .' · joined '.($joining->actual_doj?->format('d M Y') ?? '—')])
            ->all();
    }
}
