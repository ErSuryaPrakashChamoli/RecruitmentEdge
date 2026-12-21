<?php

namespace App\Filament\Pages;

use App\Enums\ConnectionStatus;
use App\Enums\HumiqEventType;
use App\Enums\HumiqHandoverStatus;
use App\Enums\IntegrationOutboxStatus;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Models\HumiqCatalogue;
use App\Models\HumiqHandover;
use App\Models\IntegrationConnection;
use App\Models\IntegrationOutboxEvent;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqCatalogues;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use App\Services\Integrations\Humiq\HumiqLists;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * The organisation's HumIQ HRMS connection: settings (credentials masked, never shown again; blank
 * keeps the stored one), connection test, switch on/off, health, event counts and the event history —
 * each event's HumIQ answer, attempts and handed-over documents, with Retry and Dismiss for a failed
 * one — and the hand-overs by status, with those someone must deal with listed (on hold, refused, a
 * document HumIQ asked to replace, a failing read-back, no answer from HumIQ for a day) — and the
 * lists RMS chooses from in HumIQ, with RMS's values HumIQ does not know yet and the action that
 * matches them. HumIQ's webhooks are listed on HumiqWebhooks. Members holding integrations.manage only.
 */
class HumiqIntegration extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 110;

    protected static ?string $navigationLabel = 'HumIQ HRMS';

    protected static ?string $title = 'HumIQ HRMS';

    protected static ?string $slug = 'humiq';

    /**
     * @var array<string, int>|null
     */
    private ?array $statusCounts = null;

    /**
     * @var array<string, int>|null
     */
    private ?array $handoverCounts = null;

    /**
     * @var Collection<int, HumiqHandover>|null
     */
    private ?Collection $handoversNeedingAttention = null;

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->can('integrations.manage');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Connection')
                ->columns(3)
                ->schema([
                    TextEntry::make('connection_status')->label('Status')->badge()
                        ->state(fn (): string => $this->connection()?->status->label() ?? 'Not set up')
                        ->color(fn (): string => $this->connection()?->status->color() ?? 'gray'),
                    TextEntry::make('health')->badge()
                        ->state(fn (): string => $this->health()['label'])
                        ->color(fn (): string => $this->health()['color']),
                    TextEntry::make('system_code')->label('Integration code')->state(fn (): ?string => $this->connection()?->config['system_code'] ?? null)->placeholder('—'),
                    TextEntry::make('base_url')->label('HumIQ URL')->state(fn (): ?string => $this->connection()?->config['base_url'] ?? null)->placeholder('—'),
                    TextEntry::make('webhook_url')->label('Webhook URL to enter in HumIQ')->copyable()->columnSpan(2)
                        ->state(fn (): ?string => ($connection = $this->connection()) !== null ? route('api.v1.hooks.humiq', $connection->public_key) : null)->placeholder('—'),
                    TextEntry::make('last_test')->label('Last connection test')
                        ->state(fn (): ?string => ($connection = $this->connection())?->last_tested_at === null ? null
                            : ($connection->last_test_ok ? 'Passed' : 'Failed').' · '.$connection->last_tested_at->diffForHumans().' — '.$connection->last_test_message)
                        ->placeholder('Never tested'),
                    TextEntry::make('last_connected_at')->label('Last successful connection')->state(fn (): ?string => $this->connection()?->last_connected_at?->diffForHumans())->placeholder('—'),
                    TextEntry::make('last_delivered_at')->label('Last delivery')->state(fn (): ?string => $this->connection()?->last_delivered_at?->diffForHumans())->placeholder('—'),
                    TextEntry::make('last_received_at')->label('Last webhook from HumIQ')->state(fn (): ?string => $this->connection()?->last_received_at?->diffForHumans())->placeholder('—'),
                    TextEntry::make('credentials_changed')->label('Credentials last changed')
                        ->state(fn (): ?string => ($connection = $this->connection()) === null ? null : ($connection->secret_rotated_at ?? $connection->created_at)?->diffForHumans())->placeholder('—'),
                    TextEntry::make('last_error')->label('Last delivery error')->state(fn (): ?string => $this->connection()?->last_error)->placeholder('—'),
                ]),
            Section::make('Event monitoring')
                ->columns(6)
                ->schema([
                    TextEntry::make('events_total')->label('Total events')->state(fn (): int => array_sum($this->statusCounts())),
                    TextEntry::make('events_delivered')->label('Delivered')->state(fn (): int => $this->statusCounts()[IntegrationOutboxStatus::Delivered->value] ?? 0),
                    TextEntry::make('events_pending')->label('Pending')
                        ->state(fn (): int => ($this->statusCounts()[IntegrationOutboxStatus::Pending->value] ?? 0) + ($this->statusCounts()[IntegrationOutboxStatus::Retrying->value] ?? 0)),
                    TextEntry::make('events_processing')->label('Sending')->state(fn (): int => $this->statusCounts()[IntegrationOutboxStatus::Processing->value] ?? 0),
                    TextEntry::make('events_failed')->label('Failed')->color('danger')->state(fn (): int => $this->statusCounts()[IntegrationOutboxStatus::Failed->value] ?? 0),
                    TextEntry::make('events_dismissed')->label('Dismissed')->state(fn (): int => $this->statusCounts()[IntegrationOutboxStatus::Dismissed->value] ?? 0),
                ]),
            Section::make('Hand-overs')
                ->columns(6)
                ->visible(fn (): bool => $this->connection() !== null)
                ->schema([
                    TextEntry::make('handovers_sent')->label('Waiting for HumIQ')->state(fn (): int => $this->handoverCounts()[HumiqHandoverStatus::Sent->value] ?? 0),
                    TextEntry::make('handovers_on_hold')->label('On hold')->color('warning')->state(fn (): int => $this->handoverCounts()[HumiqHandoverStatus::OnHold->value] ?? 0),
                    TextEntry::make('handovers_rejected')->label('Refused')->color('danger')->state(fn (): int => $this->handoverCounts()[HumiqHandoverStatus::Rejected->value] ?? 0),
                    TextEntry::make('handovers_upcoming')->label('Upcoming joiners')->state(fn (): int => $this->handoverCounts()[HumiqHandoverStatus::Upcoming->value] ?? 0),
                    TextEntry::make('handovers_joined')->label('Joined')->state(fn (): int => $this->handoverCounts()[HumiqHandoverStatus::Joined->value] ?? 0),
                    TextEntry::make('handovers_read_back')->label('Read-back problems')->color('danger')->state(fn (): int => $this->handoverCounts()['read_back_problems'] ?? 0),
                    TextEntry::make('handovers_attention')->label('Needs attention')->columnSpanFull()->html()->listWithLineBreaks()
                        ->state(fn (): array => $this->handoversNeedingAttention()->map(fn (HumiqHandover $handover): string => self::attentionLine($handover))->all())
                        ->placeholder('Nothing needs attention'),
                ]),
            Section::make('Lists from HumIQ')
                ->description('Offers and hand-overs choose the company, grade, level and salary structure from these. RMS reads them again every few hours.')
                ->columns(3)
                ->visible(fn (): bool => $this->connection() !== null)
                ->schema([
                    TextEntry::make('lists_read')->label('Last read')->state(fn (): ?string => $this->catalogue()?->fetched_at?->diffForHumans())->placeholder('Never'),
                    TextEntry::make('lists_contain')->label('What HumIQ offers')->columnSpan(2)
                        ->state(fn (): ?string => ($lists = app(HumiqCatalogues::class)->lists()) === null ? null : collect(HumiqLists::LABELS)
                            ->map(fn (string $label, string $list): string => $label.': '.count($lists->entries($list)))->implode(' · '))
                        ->placeholder('Nothing yet: names are sent and HumIQ matches them.'),
                    TextEntry::make('lists_error')->label('Last problem')->color('danger')->columnSpanFull()
                        ->state(fn (): ?string => $this->catalogue()?->last_error)
                        ->visible(fn (): bool => filled($this->catalogue()?->last_error)),
                    TextEntry::make('lists_unmatched')->label('Not known in HumIQ yet')->color('warning')->columnSpanFull()->listWithLineBreaks()
                        ->state(fn (): array => collect(app(HumiqCatalogues::class)->unmatched())
                            ->map(fn (array $names, string $list): string => HumiqLists::MATCHED[$list].': '.implode(', ', array_slice($names, 0, 15)).(count($names) > 15 ? ' and '.(count($names) - 15).' more' : ''))->values()->all())
                        ->visible(fn (): bool => app(HumiqCatalogues::class)->lists() !== null)
                        ->placeholder('Everything RMS uses is matched'),
                ]),
            EmbeddedTable::make(),
        ]);
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('configure')
                ->label(fn (): string => $this->connection() === null ? 'Set up connection' : 'Edit settings')
                ->icon('heroicon-o-cog-6-tooth')
                ->modalDescription('Enter the values HumIQ issued for this connection. Saved credentials are never shown again; leave a credential blank to keep the saved one.')
                // Filled for the first setup too: Filament ignores a field's default() once anything is filled.
                ->fillForm(fn (): array => [
                    'base_url' => ($connection = $this->connection())?->config['base_url'] ?? null,
                    'system_code' => $connection?->config['system_code'] ?? null,
                    'not_joined_reason_id' => $connection?->config['not_joined_reason_id'] ?? null,
                    'handover_requires_confirmed_joining' => HumiqHandovers::checks($connection)['requires_confirmed_joining'],
                    'handover_documents' => HumiqHandovers::checks($connection)['documents'],
                    'handover_details' => HumiqHandovers::checks($connection)['details'],
                    'enabled' => false,
                ])
                ->schema([
                    TextInput::make('base_url')->label('HumIQ URL')->required()->url()->maxLength(500)->placeholder('https://hr.example.com'),
                    TextInput::make('system_code')->label('Integration code')->required()->maxLength(64)->helperText('As shown on the connection in HumIQ.'),
                    TextInput::make('api_key')->label('API key')->password()->autocomplete('new-password')->maxLength(255)
                        ->required(fn (): bool => $this->connection() === null)->helperText(fn (): ?string => $this->connection() !== null ? 'Leave blank to keep the saved key.' : null),
                    TextInput::make('signing_secret')->label('Signing secret')->password()->autocomplete('new-password')->maxLength(255)
                        ->required(fn (): bool => $this->connection() === null)->helperText(fn (): ?string => $this->connection() !== null ? 'Leave blank to keep the saved secret.' : null),
                    TextInput::make('webhook_secret')->label('Webhook secret')->password()->autocomplete('new-password')->maxLength(255)
                        ->required(fn (): bool => $this->connection() === null)
                        ->helperText(fn (): ?string => $this->connection() !== null ? 'Leave blank to keep the saved secret. A replaced secret is still accepted for '.config('humiq.webhooks.rotation_overlap_hours', 24).' hours.' : null),
                    Select::make('not_joined_reason_id')->label('Reason recorded when HumIQ reports "not joined"')
                        ->options(fn (): array => HumiqConnectionService::notJoinedReasonOptions())
                        ->helperText('Without one, a "not joined" report waits on the HumIQ webhooks list.'),
                    Toggle::make('handover_requires_confirmed_joining')->label('A hand-over needs the candidate\'s joining confirmed'),
                    Select::make('handover_documents')->label('A hand-over needs the joining documents')
                        ->options(HumiqHandovers::documentOptions())->required()
                        ->helperText('The recruiter verifies them in RMS, and HumIQ HR once more before the person joins.'),
                    CheckboxList::make('handover_details')->label('A hand-over needs these details filled in')
                        ->options(HumiqHandovers::detailOptions())->columns(2)->bulkToggleable()
                        ->helperText('Filled by the candidate through the preboarding link, or by the recruiter, and verified by the recruiter. What HumIQ itself requires is always needed too.'),
                    Toggle::make('enabled')->label('Switch on now')->visible(fn (): bool => $this->connection() === null),
                ])
                ->action(function (array $data): void {
                    self::perform(fn (User $actor) => app(HumiqConnectionService::class)->configure($actor, $data));
                    Notification::make()->title('HumIQ settings saved')->success()->send();
                }),
            Action::make('test')
                ->label('Test connection')
                ->icon('heroicon-o-signal')
                ->visible(fn (): bool => $this->connection() !== null)
                ->action(function (): void {
                    $result = self::perform(fn (User $actor) => app(HumiqConnectionService::class)->test($actor));

                    Notification::make()->title($result['ok'] ? 'HumIQ answered' : 'Connection test failed')->body($result['message'])
                        ->color($result['ok'] ? 'success' : 'danger')->send();
                }),
            Action::make('refreshLists')
                ->label('Refresh lists')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->visible(fn (): bool => $this->connection() !== null)
                ->action(function (): void {
                    self::perform(fn (User $actor) => app(HumiqConnectionService::class)->refreshLists($actor));
                    Notification::make()->title('HumIQ\'s lists are up to date')->success()->send();
                }),
            Action::make('matchValue')
                ->label('Match a value')
                ->icon('heroicon-o-link')
                ->color('gray')
                ->visible(fn (): bool => app(HumiqCatalogues::class)->lists() !== null)
                ->modalDescription('When a name in RMS differs from HumIQ\'s, say once which HumIQ record it stands for. It applies to every offer and hand-over from now on.')
                ->schema([
                    Select::make('list')->label('What')->options(HumiqLists::MATCHED)->required()->live()
                        ->afterStateUpdated(function (Set $set): void {
                            $set('value', null);
                            $set('code', null);
                        }),
                    Select::make('value')->label('In RMS')->required()->searchable()
                        ->options(fn (Get $get): array => self::valuesToMatch((string) $get('list')))
                        ->disabled(fn (Get $get): bool => blank($get('list'))),
                    Select::make('code')->label('In HumIQ')->required()->searchable()
                        ->options(fn (Get $get): array => app(HumiqCatalogues::class)->lists()?->options((string) $get('list')) ?? [])
                        ->disabled(fn (Get $get): bool => blank($get('list'))),
                ])
                ->action(function (array $data): void {
                    self::perform(fn (User $actor) => app(HumiqConnectionService::class)->matchValue($actor, (string) $data['list'], (string) $data['value'], (string) $data['code']));
                    Notification::make()->title('Matched')->success()->send();
                }),
            Action::make('enable')
                ->label('Switch on')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription('Offers released from now on are sent to HumIQ; events waiting while it was off are sent now.')
                ->visible(fn (): bool => $this->connection()?->status === ConnectionStatus::Disabled)
                ->action(function (): void {
                    self::perform(fn (User $actor) => app(HumiqConnectionService::class)->enable($actor));
                    Notification::make()->title('HumIQ connection switched on')->success()->send();
                }),
            Action::make('disable')
                ->label('Switch off')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('Nothing is sent to or accepted from HumIQ while it is off. Offer changes made meanwhile are kept and sent, in order, when it is switched on. Offers keep working as usual.')
                ->visible(fn (): bool => $this->connection()?->status === ConnectionStatus::Active)
                ->schema([Textarea::make('reason')->required()->maxLength(255)])
                ->action(function (array $data): void {
                    self::perform(fn (User $actor) => app(HumiqConnectionService::class)->disable($actor, (string) $data['reason']));
                    Notification::make()->title('HumIQ connection switched off')->success()->send();
                }),
            Action::make('webhooks')
                ->label('Webhooks from HumIQ')
                ->color('gray')
                ->icon('heroicon-o-arrow-down-left')
                ->visible(fn (): bool => $this->connection() !== null)
                ->url(fn (): string => HumiqWebhooks::getUrl()),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => IntegrationOutboxEvent::query())
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('event_type')->label('Event')->badge()->color('gray')
                    ->formatStateUsing(fn (HumiqEventType $state): string => $state->label())
                    ->description(fn (IntegrationOutboxEvent $record): string => $record->event_id),
                TextColumn::make('candidate_reference')->label('Candidate')
                    ->description(fn (IntegrationOutboxEvent $record): ?string => $record->application_reference),
                TextColumn::make('created_at')->label('Created')->dateTime()->sortable(),
                TextColumn::make('attempts')->numeric(),
                TextColumn::make('last_response_status')->label('HumIQ answer')->placeholder('—')
                    ->description(fn (IntegrationOutboxEvent $record): ?string => $record->humiq_status),
                TextColumn::make('last_error_code')->label('Error')->placeholder('—')
                    ->description(fn (IntegrationOutboxEvent $record): ?string => $record->last_error_message !== null ? mb_strimwidth($record->last_error_message, 0, 60, '…') : null)
                    ->tooltip(fn (IntegrationOutboxEvent $record): ?string => $record->last_error_message),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (IntegrationOutboxStatus $state): string => $state->label())
                    ->color(fn (IntegrationOutboxStatus $state): string => $state->color())
                    ->description(fn (IntegrationOutboxEvent $record): ?string => self::statusNote($record)),
            ])
            ->filters([
                Filter::make('failed')->label('Failed only')->toggle()
                    ->query(fn ($query) => $query->where('status', IntegrationOutboxStatus::Failed->value)),
                SelectFilter::make('status')->options(collect(IntegrationOutboxStatus::cases())->mapWithKeys(fn (IntegrationOutboxStatus $status): array => [$status->value => $status->label()])->all()),
                SelectFilter::make('event_type')->label('Event')->options(collect(HumiqEventType::cases())->mapWithKeys(fn (HumiqEventType $type): array => [$type->value => $type->label()])->all()),
                Filter::make('reference')
                    ->schema([TextInput::make('reference')->label('Event id, candidate or application code')])
                    ->query(fn ($query, array $data) => filled($data['reference'] ?? null)
                        ? $query->where(fn ($match) => $match->where('event_id', trim((string) $data['reference']))
                            ->orWhere('candidate_reference', trim((string) $data['reference']))
                            ->orWhere('application_reference', trim((string) $data['reference'])))
                        : $query),
            ])
            ->recordActions([
                Action::make('history')
                    ->label('Attempts')
                    ->icon('heroicon-o-clock')
                    ->color('gray')
                    ->modalHeading(fn (IntegrationOutboxEvent $record): string => $record->event_type->label().' · '.$record->event_id)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (IntegrationOutboxEvent $record): View => view('filament.pages.humiq-event-history', [
                        'event' => $record,
                        'attempts' => $record->attemptHistory()->get(),
                        'documents' => $record->documentTransfers()->orderBy('id')->get(),
                    ])),
                Action::make('retry')
                    ->icon('heroicon-o-arrow-path')
                    ->requiresConfirmation()
                    ->modalDescription('Sends the same event (same event id) to HumIQ again, with a fresh set of attempts.')
                    ->visible(fn (IntegrationOutboxEvent $record): bool => $record->status === IntegrationOutboxStatus::Failed)
                    ->action(function (IntegrationOutboxEvent $record): void {
                        self::perform(fn (User $actor) => app(HumiqConnectionService::class)->retry($record, $actor));
                        Notification::make()->title('Event queued again')->success()->send();
                    }),
                Action::make('dismiss')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('The event is not sent; the candidate\'s later events go ahead. Record why, for the audit trail.')
                    ->visible(fn (IntegrationOutboxEvent $record): bool => $record->status === IntegrationOutboxStatus::Failed)
                    ->schema([Textarea::make('reason')->required()->maxLength(255)])
                    ->action(function (IntegrationOutboxEvent $record, array $data): void {
                        self::perform(fn (User $actor) => app(HumiqConnectionService::class)->dismiss($record, $actor, (string) $data['reason']));
                        Notification::make()->title('Event dismissed')->success()->send();
                    }),
            ])
            ->recordUrl(null);
    }

    private static function statusNote(IntegrationOutboxEvent $record): ?string
    {
        return match ($record->status) {
            IntegrationOutboxStatus::Pending, IntegrationOutboxStatus::Retrying => $record->waitsForEarlierEvent()
                ? 'Waiting for an earlier event of this candidate'
                : ($record->next_retry_at?->isFuture() ? 'Next try '.$record->next_retry_at->diffForHumans() : null),
            IntegrationOutboxStatus::Delivered => $record->delivered_at?->diffForHumans(),
            IntegrationOutboxStatus::Failed => $record->failed_at?->diffForHumans(),
            IntegrationOutboxStatus::Dismissed => $record->dismiss_reason !== null ? mb_strimwidth($record->dismiss_reason, 0, 40, '…') : null,
            default => null,
        };
    }

    /**
     * RMS's values of $list with what each stands for in HumIQ, those HumIQ does not know first.
     *
     * @return array<string, string>
     */
    private static function valuesToMatch(string $list): array
    {
        $catalogues = app(HumiqCatalogues::class);
        $lists = $catalogues->lists();

        return collect($catalogues->rmsValues($list))
            ->map(fn (string $name, int|string $value): array => ['name' => $name, 'humiq' => $lists?->name($list, $lists->match($list, (string) $value, $name))])
            ->sortBy(fn (array $row): int => $row['humiq'] === null ? 0 : 1)
            ->map(fn (array $row): string => $row['name'].' → '.($row['humiq'] ?? 'not matched'))
            ->all();
    }

    private function catalogue(): ?HumiqCatalogue
    {
        return app(HumiqCatalogues::class)->current();
    }

    private function connection(): ?IntegrationConnection
    {
        return HumiqConnectionService::current();
    }

    /**
     * @return array{label: string, color: string}
     */
    private function health(): array
    {
        $connection = $this->connection();

        return match (true) {
            $connection === null => ['label' => 'Not set up', 'color' => 'gray'],
            $connection->status !== ConnectionStatus::Active => ['label' => 'Switched off', 'color' => 'gray'],
            ($this->statusCounts()[IntegrationOutboxStatus::Failed->value] ?? 0) > 0 => ['label' => 'Failed events need attention', 'color' => 'danger'],
            (int) $connection->consecutive_failures > 0 => ['label' => 'Retrying', 'color' => 'warning'],
            $connection->last_connected_at === null => ['label' => 'Not yet connected', 'color' => 'warning'],
            default => ['label' => 'Healthy', 'color' => 'success'],
        };
    }

    /**
     * The connection's hand-overs by status, and the open ones whose read-back from HumIQ fails.
     *
     * @return array<string, int>
     */
    private function handoverCounts(): array
    {
        if ($this->handoverCounts !== null) {
            return $this->handoverCounts;
        }

        $mine = fn () => HumiqHandover::query()->where('integration_connection_id', $this->connection()?->getKey());

        return $this->handoverCounts = $mine()->toBase()
            ->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status')
            ->map(fn (mixed $count): int => (int) $count)->all()
            + ['read_back_problems' => $mine()->whereIn('status', HumiqHandoverStatus::openValues())->whereNotNull('reconcile_error')->count()];
    }

    /**
     * Open hand-overs someone must deal with, latest change first (at most 25).
     *
     * @return Collection<int, HumiqHandover>
     */
    private function handoversNeedingAttention(): Collection
    {
        return $this->handoversNeedingAttention ??= HumiqHandover::query()
            ->where('integration_connection_id', $this->connection()?->getKey())
            ->whereIn('status', HumiqHandoverStatus::openValues())
            ->where(fn ($query) => $query->whereIn('status', [HumiqHandoverStatus::OnHold->value, HumiqHandoverStatus::Rejected->value])
                ->orWhereNotNull('reconcile_error')
                // HumIQ asked for a file again after the latest send (sending again moves handed_over_at on).
                ->orWhere(fn ($asked) => $asked->where('last_acknowledgement', 'document.correction_requested')->whereColumn('last_acknowledged_at', '>=', 'handed_over_at'))
                ->orWhere(fn ($silent) => $silent->where('status', HumiqHandoverStatus::Sent->value)->where('handed_over_at', '<=', now()->subDay())))
            ->with('candidate')
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->limit(25)
            ->get();
    }

    private static function attentionLine(HumiqHandover $handover): string
    {
        $why = match (true) {
            $handover->reconcile_error !== null => 'Read-back from HumIQ failed: '.$handover->reconcile_error,
            in_array($handover->status, [HumiqHandoverStatus::OnHold, HumiqHandoverStatus::Rejected], true) => $handover->status->label().' — '
                .(implode('; ', $handover->reasonLines()) ?: ($handover->action_by === 'sender' ? 'RMS must act' : 'Waiting on HumIQ HR')),
            $handover->last_acknowledgement === 'document.correction_requested' => 'HumIQ asked for a document to be replaced',
            default => 'No answer from HumIQ since '.$handover->handed_over_at->diffForHumans(),
        };

        return '<a href="'.e(CandidateResource::getUrl('view', ['record' => $handover->candidate_id])).'" class="underline">'.e($handover->reference).'</a>'
            .' · '.e($handover->candidate?->full_name ?? '—').' · '.e($why);
    }

    /**
     * @return array<string, int>
     */
    private function statusCounts(): array
    {
        return $this->statusCounts ??= IntegrationOutboxEvent::query()->toBase()
            ->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status')
            ->map(fn (mixed $count): int => (int) $count)->all();
    }

    /**
     * @template T
     *
     * @param  callable(User): T  $work
     * @return T
     */
    private static function perform(callable $work): mixed
    {
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof User, 403);

        try {
            return $work($actor);
        } catch (DomainException $e) {
            Notification::make()->title('Not done')->body($e->getMessage())->danger()->persistent()->send();

            throw new Halt;
        }
    }
}
