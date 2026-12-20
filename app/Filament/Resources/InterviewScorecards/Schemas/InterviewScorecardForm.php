<?php

namespace App\Filament\Resources\InterviewScorecards\Schemas;

use App\Models\InterviewScorecard;
use App\Services\InterviewRatings\InterviewScorecardService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class InterviewScorecardForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Round type')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->placeholder('e.g. Hiring Manager Round')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        TextInput::make('weight')
                            ->label('Weightage in the final rating')
                            ->helperText('Compared with the other rounds. With the HR Round at 30 and the Hiring Manager Round at 70, the hiring manager decides 70% of the final rating.')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(100)
                            ->default(InterviewScorecard::DEFAULT_WEIGHT)
                            ->required(),
                        TextInput::make('pass_percent')
                            ->label('Minimum for this round')
                            ->helperText('Optional. A candidate rated below it in this round cannot go ahead, whatever the other rounds say.')
                            ->placeholder('No separate minimum')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(100)
                            ->suffix('%'),
                        Textarea::make('description')
                            ->label('Notes')
                            ->rows(2)
                            ->maxLength(500)
                            ->columnSpanFull(),
                    ]),
                Section::make('What is rated')
                    ->description('The interviewer rates each factor from 1 (Poor) to 5 (Excellent). Changes apply to feedback given from now on; ratings already given keep the factors and weightage they were given under.')
                    ->schema([
                        Repeater::make('factors')
                            ->hiddenLabel()
                            ->table([
                                TableColumn::make('Factor')->markAsRequired(),
                                TableColumn::make('Weightage')->markAsRequired()->width('9rem'),
                                TableColumn::make('What to look for')->width('45%'),
                            ])
                            ->minItems(1)
                            ->maxItems(InterviewScorecardService::MAX_FACTORS)
                            ->default([['name' => null, 'weight' => 100, 'description' => null]])
                            ->addActionLabel('Add factor')
                            ->hintAction(Action::make('shareEqually')
                                ->label('Share weightage equally')
                                ->visible(fn (?string $operation): bool => $operation !== 'view')
                                ->action(fn (Get $get, Set $set) => $set('factors', self::shareEqually($get('factors') ?? []))))
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (($total = self::total($value)) !== 100) {
                                    $fail("The weightage adds up to {$total}%. It must be exactly 100%.");
                                }
                            })
                            ->schema([
                                Hidden::make('key'),
                                TextInput::make('name')
                                    ->label('Factor')
                                    ->placeholder('e.g. Communication')
                                    ->required()
                                    ->distinct()
                                    ->maxLength(100),
                                TextInput::make('weight')
                                    ->label('Weightage')
                                    ->integer()
                                    ->minValue(1)
                                    ->maxValue(100)
                                    ->suffix('%')
                                    ->live(onBlur: true)
                                    ->required(),
                                TextInput::make('description')
                                    ->label('What to look for')
                                    ->placeholder('Optional, shown to the interviewer')
                                    ->maxLength(255),
                            ]),
                        Text::make(fn (Get $get): string => 'Total weightage: '.self::total($get('factors')).'%'.(self::total($get('factors')) === 100 ? '' : '. It must be exactly 100%.'))
                            ->color(fn (Get $get): string => self::total($get('factors')) === 100 ? 'success' : 'danger'),
                    ]),
            ]);
    }

    private static function total(mixed $factors): int
    {
        return (int) collect(is_array($factors) ? $factors : [])->sum(fn (mixed $factor): int => (int) ($factor['weight'] ?? 0));
    }

    /**
     * 100% over the factors listed; what does not divide evenly goes to the first ones.
     *
     * @param  array<string, array<string, mixed>>  $factors
     * @return array<string, array<string, mixed>>
     */
    private static function shareEqually(array $factors): array
    {
        $count = max(1, count($factors));
        $position = 0;

        return array_map(function (array $factor) use ($count, &$position): array {
            return [...$factor, 'weight' => intdiv(100, $count) + ($position++ < 100 % $count ? 1 : 0)];
        }, $factors);
    }
}
