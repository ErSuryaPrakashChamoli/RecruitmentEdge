<?php

namespace App\Filament\Pages;

use App\Enums\SalaryApprover;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Models\SalaryApprovalLevel;
use App\Models\User;
use App\Services\SalaryApprovals\SalaryApprovalLevels;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Who approves a salary before it is offered: the administrator adds the levels, says who decides at each, and drags them
 * into the order a salary goes through them. Without a level, offers need no approval of their salary.
 *
 * @property-read Schema $form
 */
class SalaryApprovalLevelsPage extends Page
{
    use GuardsDomainExceptions;

    protected static ?string $slug = 'salary-approval-levels';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCheckBadge;

    protected static string|UnitEnum|null $navigationGroup = 'Templates & Setup';

    protected static ?int $navigationSort = 26;

    protected static ?string $navigationLabel = 'Salary Approval Levels';

    protected static ?string $title = 'Salary approval levels';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->can('settings.manage');
    }

    public function mount(): void
    {
        $this->fillWithLevels();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('Save levels')->submit('save')->keyBindings(['mod+s']),
                    ]),
                ]),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $approvers = fn (Get $get): ?SalaryApprover => ($chosen = $get('approver')) instanceof SalaryApprover ? $chosen : SalaryApprover::tryFrom((string) $chosen);

        return $schema->statePath('data')->components([
            Section::make('Who approves a salary, and in which order')
                ->description('The recruiter sends the whole salary, with its breakup and every statutory item. It goes to level 1 first and to the next one only when that level has approved it. Every level can change the salary before approving it. After the last one, the recruiter sends the offer with exactly the approved salary. Without a level here, salaries need no approval.')
                ->schema([
                    Repeater::make('levels')
                        ->hiddenLabel()
                        ->addActionLabel('Add a level')
                        ->defaultItems(0)
                        ->maxItems(SalaryApprovalLevels::MOST)
                        ->reorderableWithButtons()
                        ->itemLabel(fn (array $state, ?int $index): string => ($index === null ? '' : 'Level '.($index + 1).': ').(filled($state['name'] ?? null) ? $state['name'] : 'New level'))
                        ->columns(['default' => 1, 'lg' => 3])
                        ->schema([
                            Hidden::make('id'),
                            TextInput::make('name')->label('Name of the level')->placeholder('For example, Finance')->required()->maxLength(80)->live(onBlur: true),
                            Select::make('approver')
                                ->label('Who approves')
                                ->options(SalaryApprover::options())
                                ->default(SalaryApprover::People->value)
                                ->selectablePlaceholder(false)
                                ->required()
                                ->live()
                                ->helperText(fn (Get $get): ?string => match ($approvers($get)) {
                                    SalaryApprover::Manager, SalaryApprover::SecondManager => 'By the reporting lines of the recruiter. Somebody without a login is passed over.',
                                    SalaryApprover::Role => 'Any one of them can decide.',
                                    SalaryApprover::FinalRoundInterviewer => 'Whoever held the candidate\'s last round: the Final round, or the highest round there was. Somebody without a login is passed over.',
                                    default => null,
                                }),
                            Select::make('user_ids')
                                ->label('People')
                                ->options(fn (): array => app(SalaryApprovalLevels::class)->peopleOptions())
                                ->multiple()
                                ->searchable()
                                ->required()
                                ->visible(fn (Get $get): bool => $approvers($get) === SalaryApprover::People)
                                ->helperText('With more than one, any one of them can decide.'),
                            Select::make('role_key')
                                ->label('Role')
                                ->options(fn (): array => app(SalaryApprovalLevels::class)->roleOptions())
                                ->searchable()
                                ->required()
                                ->visible(fn (Get $get): bool => $approvers($get) === SalaryApprover::Role),
                        ]),
                ]),
            Section::make('Good to know')
                ->compact()
                ->schema([
                    TextEntry::make('notes')->hiddenLabel()->listWithLineBreaks()->bulleted()->state([
                        'Nobody approves a salary they sent themselves. Give each level at least one more person, or a salary cannot be sent. A recruiter who held the last round cannot send a salary to a level of "The interviewer of the final round".',
                        'An approver needs no other permission: whoever you choose here sees the salaries that come to them.',
                        'If you change the levels, salaries already sent keep the levels they were sent with. If you change who approves at a level, that counts at once.',
                        'If a released offer is revised with another salary, that salary goes through the same levels.',
                    ]),
                ]),
        ]);
    }

    public function save(): void
    {
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof User, 403);
        $levels = array_values($this->form->getState()['levels'] ?? []);

        self::guarded('Levels not saved', fn () => app(SalaryApprovalLevels::class)->save($levels, $actor));
        $this->fillWithLevels();

        Notification::make()
            ->title($levels === [] ? 'Salaries need no approval now' : 'Levels saved')
            ->body($levels === [] ? null : 'From now on, a salary has to be approved before the offer can go to the candidate.')
            ->success()
            ->send();
    }

    private function fillWithLevels(): void
    {
        $this->form->fill(['levels' => app(SalaryApprovalLevels::class)->all()->map(fn (SalaryApprovalLevel $level): array => [
            'id' => $level->id,
            'name' => $level->name,
            'approver' => $level->approver->value,
            'user_ids' => $level->user_ids ?? [],
            'role_key' => $level->role_key,
        ])->all()]);
    }
}
