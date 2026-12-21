<?php

namespace App\Filament\Pages;

use App\Enums\StatutoryItem;
use App\Enums\StatutoryRuleCheck;
use App\Filament\Concerns\GuardsDomainExceptions;
use App\Filament\Support\StatutoryRuleFields;
use App\Models\StatutoryRuleChange;
use App\Services\ClientRegion;
use App\Services\Metrics\MetricPeriod;
use App\Services\Salary\IndianStates;
use App\Services\Salary\StatutoryRule;
use App\Services\Salary\StatutoryRuleChanges;
use App\Services\Salary\StatutoryRules;
use App\Services\Salary\StatutoryRuleText;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * The statutory rules the salary breakup of an offer is worked out with, all over India and by state, with the date each
 * applies from and where it comes from. When a law changes, an administrator records the new figures here from a date;
 * released offers keep theirs.
 */
class StatutoryRulesPage extends Page implements HasTable
{
    use GuardsDomainExceptions, InteractsWithTable;

    protected static ?string $slug = 'statutory-rules';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|UnitEnum|null $navigationGroup = 'Templates & Setup';

    protected static ?int $navigationSort = 24;

    protected static ?string $navigationLabel = 'Statutory Rules';

    protected static ?string $title = 'Statutory rules';

    public static function canAccess(): bool
    {
        return ClientRegion::isIndia() && (bool) Filament::auth()->user()?->can('settings.manage');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, array $filters): Collection => $this->rules($search, $filters))
            ->paginated(false)
            ->description('Each figure says how it was checked, last on '.Carbon::parse((string) config('statutory_rules.checked_on'))->format('j F Y').'. No legal adviser has confirmed them: go through the ones you use with your payroll adviser.')
            ->searchable()
            ->searchPlaceholder('Search by rule or state')
            ->columns([
                TextColumn::make('rule')->label('Rule')->weight('medium')->description(fn (array $record): string => $record['place']),
                TextColumn::make('figures')->label('What applies')->wrap()->width('32%')->description(fn (array $record): ?string => $record['outside']),
                TextColumn::make('from')->label('In force from')->date(),
                TextColumn::make('source')->label('Where it comes from')->wrap()->width('26%')->size('xs')->color('gray')->limit(160)->tooltip(fn (array $record): string => $record['source']),
                TextColumn::make('checked')
                    ->label('Checked against')
                    ->badge()
                    ->wrap()
                    ->width('22%')
                    ->color(fn (array $record): string => $record['check_color'])
                    ->description(fn (array $record): ?string => $record['check_note'])
                    ->tooltip(fn (array $record): ?string => $record['check_explanation']),
            ])
            ->filters([
                SelectFilter::make('item')->label('Rule')->options(self::ruleOptions()),
                SelectFilter::make('checked')->label('Checked against')->options(collect(StatutoryRuleCheck::cases())->mapWithKeys(fn (StatutoryRuleCheck $check): array => [$check->value => $check->label()])->all()),
                SelectFilter::make('state')->label('State')->options(fn (): array => IndianStates::options())->searchable(),
                Filter::make('not_levied')->label('Also show states without it')->toggle(),
            ])
            ->recordActions([
                Action::make('change')
                    ->label('Change from a date')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->modalHeading(fn (array $record): string => "{$record['rule']}, {$record['place']}")
                    ->modalDescription('The figures so far stay in force until the date you enter. Offers already released keep their breakup.')
                    ->modalSubmitActionLabel('Record the change')
                    ->modalWidth(Width::ThreeExtraLarge)
                    ->fillForm(fn (array $record): array => [
                        ...StatutoryRuleFields::state($record['code'], $record['parameters'], $record['levied']),
                        'effective_from' => MetricPeriod::now()->toDateString(),
                    ])
                    ->schema(fn (array $record): array => [
                        DatePicker::make('effective_from')->label('In force from')->required(),
                        ...StatutoryRuleFields::make($record['code']),
                        TextInput::make('change_source')->label('Where the change comes from')->placeholder('Notification or gazette number and date')->required()->maxLength(500),
                    ])
                    ->action(fn (array $record, array $data) => $this->record($record, $data)),
                Action::make('takeBack')
                    ->label('Take back')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('danger')
                    ->visible(fn (array $record): bool => $record['change_id'] !== null)
                    ->requiresConfirmation()
                    ->modalDescription('Removes this change, recorded here by mistake. The rule before it applies again.')
                    ->action(fn (array $record) => $this->takeBack((int) $record['change_id'])),
            ])
            ->emptyStateHeading('No rule found')
            ->emptyStateIcon(Heroicon::OutlinedScale);
    }

    /**
     * Each rule as it is today, and every change recorded for a later date.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<string, array<string, mixed>>
     */
    private function rules(?string $search, array $filters): Collection
    {
        $rules = app(StatutoryRules::class);
        $today = MetricPeriod::now()->toDateString();
        $all = array_map(fn (string $code): array => [$code, null], ['pf', 'esi', 'gratuity', 'bonus', StatutoryRules::WAGES, StatutoryRules::INCOME_TAX]);

        foreach ([StatutoryItem::ProfessionalTax, StatutoryItem::LabourWelfareFund] as $item) {
            foreach (array_keys(IndianStates::options()) as $state) {
                $all[] = [$item->value, $state];
            }
        }

        $names = self::ruleOptions();

        return collect($all)->flatMap(function (array $one) use ($rules, $today, $names): array {
            [$code, $state] = $one;
            $inForce = $rules->for($code, $state, $today);
            $levied = $state === null || $rules->levies(StatutoryItem::from($code), $state, $today);
            $later = $rules->versions($code, $state)->filter(fn (StatutoryRule $rule): bool => $rule->from > $today);
            $row = fn (?StatutoryRule $rule, bool $levied): array => [
                'code' => $code,
                'state' => $state,
                'rule' => $names[$code],
                'place' => IndianStates::name($state) ?? 'All over India',
                'parameters' => $rule->parameters ?? [],
                'levied' => $levied,
                'figures' => match (true) {
                    ! $levied => 'Not levied in this state.',
                    $rule === null => 'Levied, but its figures are not on record. Add them with "Change from a date".',
                    default => StatutoryRuleText::of($rule),
                },
                'outside' => $levied ? $rule?->outside : null,
                'from' => $rule?->from,
                'source' => $rule->source ?? '',
                'checked' => match (true) {
                    $rule?->change !== null => $rule->from > $today ? 'Recorded by you, not yet in force' : 'Recorded by you',
                    default => $rule?->check?->label(),
                },
                'check' => $rule?->check?->value,
                'check_color' => $rule?->check?->color() ?? 'info',
                'check_explanation' => $rule?->check?->explanation(),
                'check_note' => $rule?->checkNote,
                'change_id' => $rule?->change?->id,
            ];

            return [
                trim("{$code}-{$state}", '-') => $row($inForce, $levied),
                ...$later->mapWithKeys(fn (StatutoryRule $rule): array => [trim("{$code}-{$state}", '-')."-{$rule->change?->id}" => $row($rule, (bool) ($rule->parameters[StatutoryRules::LEVIED] ?? true))])->all(),
            ];
        })
            ->when(! ($filters['not_levied']['isActive'] ?? false) && blank($filters['state']['value'] ?? null) && blank($search), fn (Collection $rows): Collection => $rows->where('levied', true))
            ->when($filters['item']['value'] ?? null, fn (Collection $rows, string $code): Collection => $rows->where('code', $code))
            ->when($filters['checked']['value'] ?? null, fn (Collection $rows, string $check): Collection => $rows->where('check', $check))
            ->when($filters['state']['value'] ?? null, fn (Collection $rows, string $state): Collection => $rows->where('state', $state))
            ->when(filled($search), fn (Collection $rows): Collection => $rows->filter(fn (array $row): bool => Str::contains("{$row['rule']} {$row['place']}", $search, ignoreCase: true)));
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $data
     */
    private function record(array $record, array $data): void
    {
        self::guarded('Not recorded', fn (): StatutoryRuleChange => app(StatutoryRuleChanges::class)->record(
            $record['code'],
            $record['state'],
            $data['effective_from'],
            StatutoryRuleFields::parameters($record['code'], $data, $record['parameters']),
            $data['change_source'],
            auth()->user(),
        ));

        Notification::make()->title('Change recorded')->body('In force from '.Carbon::parse($data['effective_from'])->format('d M Y').'.')->success()->send();
    }

    private function takeBack(int $changeId): void
    {
        self::guarded('Not taken back', fn () => app(StatutoryRuleChanges::class)->remove(StatutoryRuleChange::query()->findOrFail($changeId), auth()->user()));

        Notification::make()->title('Change taken back')->success()->send();
    }

    /**
     * @return array<string, string>
     */
    private static function ruleOptions(): array
    {
        return [...collect(StatutoryItem::cases())->mapWithKeys(fn (StatutoryItem $item): array => [$item->value => $item->label()])->all(), StatutoryRules::WAGES => 'What counts as wages', StatutoryRules::INCOME_TAX => 'Income tax'];
    }
}
