<?php

namespace App\Filament\Pages;

use App\Enums\ConnectionStatus;
use App\Enums\HumiqEventType;
use App\Enums\IntegrationOutboxStatus;
use App\Models\IntegrationConnection;
use App\Models\IntegrationOutboxEvent;
use App\Models\User;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use App\Services\Integrations\Humiq\HumiqHandovers;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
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
use UnitEnum;

/**
 * The organisation's HumIQ HRMS connection: settings (credentials masked, never shown again; blank
 * keeps the stored one), connection test, switch on/off, health, event counts and the event history —
 * each event's HumIQ answer, attempts and handed-over documents, with Retry and Dismiss for a failed
 * one. HumIQ's webhooks are listed on HumiqWebhooks. Members holding integrations.manage only.
 */
class HumiqIntegration extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $navigationLabel = 'HumIQ HRMS';

    protected static ?string $title = 'HumIQ HRMS';

    protected static ?string $slug = 'humiq';

    /**
     * @var array<string, int>|null
     */
    private ?array $statusCounts = null;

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
                ->fillForm(fn (): array => ($connection = $this->connection()) === null ? ['enabled' => false] : [
                    'base_url' => $connection->config['base_url'] ?? null,
                    'system_code' => $connection->config['system_code'] ?? null,
                    'not_joined_reason_id' => $connection->config['not_joined_reason_id'] ?? null,
                    'handover_requires_confirmed_joining' => HumiqHandovers::checks($connection)['requires_confirmed_joining'],
                    'handover_documents' => HumiqHandovers::checks($connection)['documents'],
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
                    Toggle::make('handover_requires_confirmed_joining')->label('A hand-over needs the candidate\'s joining confirmed')->default(true),
                    Select::make('handover_documents')->label('A hand-over needs the joining documents')
                        ->options(HumiqHandovers::documentOptions())->default(HumiqHandovers::DOCUMENTS_SUBMITTED)->required()
                        ->helperText('HumIQ HR verifies every document again before the person joins.'),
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
