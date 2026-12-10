<?php

namespace App\Filament\Pages;

use App\Enums\InboundWebhookStatus;
use App\Models\InboundWebhookEvent;
use App\Models\IntegrationConnection;
use App\Models\User;
use App\Services\Integrations\Connections\HumiqConnection;
use App\Services\Integrations\Humiq\HumiqConnectionService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * The webhooks HumIQ sent this organisation (employee created, joined, not joined, joining date
 * changed): each stored once per delivery id, its outcome, and "Process again" for one that failed
 * or was ignored. Reached from the HumIQ HRMS page.
 */
class HumiqWebhooks extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowDownLeft;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $title = 'Webhooks from HumIQ';

    protected static ?string $slug = 'humiq/webhooks';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->can('integrations.manage');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => InboundWebhookEvent::query()
                ->whereIn('integration_connection_id', IntegrationConnection::query()->where('type', HumiqConnection::KEY)->select('id'))
                ->select(['id', 'tenant_id', 'integration_connection_id', 'external_id', 'type', 'status', 'attempts', 'received_at', 'processed_at', 'last_error', 'result', 'reprocess_count']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('type')->label('Event')->badge()->color('gray')->description(fn (InboundWebhookEvent $record): string => $record->external_id),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (InboundWebhookStatus $state): string => $state->label())
                    ->color(fn (InboundWebhookStatus $state): string => $state->color()),
                TextColumn::make('result')->label('Result')->placeholder('—')
                    ->state(fn (InboundWebhookEvent $record): ?string => $record->result !== null ? (string) ($record->result['outcome'] ?? json_encode($record->result)) : null),
                TextColumn::make('last_error')->label('Error')->limit(50)->tooltip(fn (InboundWebhookEvent $record): ?string => $record->last_error)->placeholder('—'),
                TextColumn::make('attempts')->numeric(),
                TextColumn::make('received_at')->label('Received')->dateTime(),
            ])
            ->filters([
                SelectFilter::make('status')->options(collect(InboundWebhookStatus::cases())->mapWithKeys(fn (InboundWebhookStatus $status): array => [$status->value => $status->label()])->all()),
            ])
            ->recordActions([
                Action::make('reprocess')
                    ->label('Process again')
                    ->icon('heroicon-o-arrow-path')
                    ->requiresConfirmation()
                    ->visible(fn (InboundWebhookEvent $record): bool => in_array($record->status, [InboundWebhookStatus::Failed, InboundWebhookStatus::Ignored], true))
                    ->action(function (InboundWebhookEvent $record): void {
                        $actor = Filament::auth()->user();
                        abort_unless($actor instanceof User, 403);

                        try {
                            app(HumiqConnectionService::class)->reprocessWebhook($record, $actor);
                        } catch (DomainException $e) {
                            Notification::make()->title('Not done')->body($e->getMessage())->danger()->persistent()->send();

                            throw new Halt;
                        }

                        Notification::make()->title('Webhook queued again')->success()->send();
                    }),
            ])
            ->recordUrl(null);
    }
}
