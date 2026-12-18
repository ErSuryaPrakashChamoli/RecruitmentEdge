<?php

namespace App\Filament\Resources\CalendarConnections\Tables;

use App\Models\CalendarConnection;
use App\Services\Integrations\Calendar\CalendarConnectionService;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class CalendarConnectionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('employee.first_name')->label('Employee')->formatStateUsing(fn (CalendarConnection $record) => $record->employee?->fullName()),
                TextColumn::make('provider')->formatStateUsing(fn (string $state) => $state === 'google_calendar' ? 'Google Calendar' : 'Microsoft 365'),
                TextColumn::make('account_email')->placeholder('—'),
                TextColumn::make('calendar_id')->label('Calendar')->formatStateUsing(fn (CalendarConnection $record) => $record->calendarLabel()),
                TextColumn::make('status')->badge()->color(fn (string $state) => match ($state) {
                    'active' => 'success', 'error' => 'danger', default => 'gray'
                }),
                TextColumn::make('last_error')->placeholder('—')->limit(50)->toggleable(),
                TextColumn::make('last_synced_at')->since()->placeholder('Never'),
            ])
            ->recordActions([
                Action::make('choose_calendar')
                    ->label('Choose calendar')
                    ->icon('heroicon-o-calendar-days')
                    ->color('gray')
                    ->visible(fn (CalendarConnection $record): bool => $record->isActive())
                    ->authorize('selectCalendar')
                    ->modalDescription('New and changed interviews go to this calendar; interviews already in your calendar move there at their next change. Busy times are read from this calendar and your primary one.')
                    ->schema(fn (CalendarConnection $record): array => [
                        Select::make('calendar_id')
                            ->label('Calendar')
                            // Lazy: the provider is asked only when the modal opens, never while the table renders.
                            ->options(fn (): array => self::calendarOptions($record))
                            ->default($record->calendar_id)
                            ->required(),
                    ])
                    ->action(function (CalendarConnection $record, array $data): void {
                        try {
                            app(CalendarConnectionService::class)->chooseCalendar($record, (string) $data['calendar_id']);
                        } catch (DomainException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            throw new Halt;
                        }

                        Notification::make()->title('Calendar chosen')->success()->send();
                    }),
                Action::make('disconnect')
                    ->label('Disconnect')
                    ->icon('heroicon-o-link-slash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Interviews stop being added to this calendar and RecruitmentEdge gives up its access to the account (revoked at Google). Events already in the calendar stay there.')
                    ->visible(fn (CalendarConnection $record): bool => $record->status !== 'disconnected' && (bool) auth()->user()?->can('update', $record))
                    ->action(function (CalendarConnection $record): void {
                        app(CalendarConnectionService::class)->disconnect($record);
                        Notification::make()->title('Calendar disconnected')->success()->send();
                    }),
            ])
            ->emptyStateHeading('No calendar connected')
            ->emptyStateDescription('Connect your Google or Microsoft calendar so interviews appear there automatically and self-scheduling avoids your busy times.')
            ->emptyStateIcon('heroicon-o-calendar');
    }

    /**
     * The owner's writable calendars, the primary one keyed `primary` (as stored).
     *
     * @return array<string, string>
     */
    private static function calendarOptions(CalendarConnection $record): array
    {
        try {
            $calendars = app(CalendarConnectionService::class)->availableCalendars($record);
        } catch (DomainException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return [];
        }

        return collect($calendars)
            ->mapWithKeys(fn (array $calendar) => [$calendar['primary'] ? 'primary' : $calendar['id'] => $calendar['primary'] ? $calendar['name'].' (primary)' : $calendar['name']])
            ->all();
    }
}
