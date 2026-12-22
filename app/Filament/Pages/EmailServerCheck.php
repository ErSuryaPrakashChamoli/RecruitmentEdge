<?php

namespace App\Filament\Pages;

use App\Enums\MailCheckKind;
use App\Enums\MailCheckOutcome;
use App\Models\MailCheck;
use App\Models\User;
use App\Services\Communication\MailCheckService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\TextSize;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use UnitEnum;

/**
 * The email (SMTP) check (owner's request, 2026-12-22): the mail settings this install sends with (from the server's
 * .env, the password only as set or not), a connection test, a test email, and the log of both with the mail errors the
 * application ran into while sending its own email. Members holding settings.manage; each person may run a few checks
 * every few minutes.
 *
 * @see MailCheckService
 */
class EmailServerCheck extends Page implements HasTable
{
    use InteractsWithTable;

    public const int CHECKS_PER_WINDOW = 10;

    public const int WINDOW_SECONDS = 600;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 165;

    protected static ?string $navigationLabel = 'Email (SMTP) check';

    protected static ?string $title = 'Email (SMTP) check';

    protected static ?string $slug = 'email-check';

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->can('settings.manage');
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function mailSettings(): array
    {
        return app(MailCheckService::class)->settings();
    }

    public function content(Schema $schema): Schema
    {
        $settings = $this->mailSettings;

        return $schema->components([
            Callout::make('Email is not sent from this install')
                ->description('MAIL_MAILER is "'.$settings['mailer'].'": nobody receives email. Set MAIL_MAILER=smtp and your mail server\'s details in .env.')
                ->danger()
                ->visible(! $settings['sends_email']),
            Callout::make('Outside production, email goes only to allowed addresses')
                ->description('This install runs as "'.$settings['environment'].'". '.($settings['guard_redirect_to'] !== null
                    ? 'Email to anyone not in OUTBOUND_ALLOW_EMAILS goes to the test inbox '.$settings['guard_redirect_to'].' instead.'
                    : 'Email to anyone not in OUTBOUND_ALLOW_EMAILS is not sent at all.'))
                ->warning()
                ->visible($settings['guard_active']),
            Section::make('Settings in use')
                ->description('Read from the server\'s .env file (MAIL_…). After changing them, run "php artisan config:cache" if the configuration is cached, and "php artisan queue:restart" so the queue workers send with the new ones.')
                ->columns(4)
                ->schema([
                    TextEntry::make('mailer')->label('Mailer (MAIL_MAILER)')->state($settings['mailer'])->badge()->color($settings['sends_email'] ? 'success' : 'danger'),
                    TextEntry::make('host')->label('Server (MAIL_HOST)')->state($settings['host'])->placeholder('—')->copyable(),
                    TextEntry::make('port')->label('Port (MAIL_PORT)')->state($settings['port'])->placeholder('—'),
                    TextEntry::make('encryption')->label('Encryption (MAIL_SCHEME)')->state($settings['encryption']),
                    TextEntry::make('username')->label('Username (MAIL_USERNAME)')->state($settings['username'])->placeholder('Not set'),
                    TextEntry::make('password')->label('Password (MAIL_PASSWORD)')->state($settings['password_set'] ? 'Set (never shown)' : 'Not set')
                        ->color($settings['password_set'] || $settings['username'] === null ? null : 'danger'),
                    TextEntry::make('from')->label('From (MAIL_FROM_ADDRESS)')->state($settings['from_address'])->placeholder('Not set')
                        ->helperText($settings['from_name']),
                    TextEntry::make('timeout')->label('Gives up after (MAIL_TIMEOUT)')->state($settings['timeout'] === null ? null : $settings['timeout'].' seconds')->placeholder('—'),
                    TextEntry::make('cached')->label('Configuration')->columnSpan(2)
                        ->state($settings['config_cached'] ? 'Cached: a change to .env applies only after "php artisan config:cache"' : 'Not cached: a change to .env applies at once (queue workers after a restart)'),
                ]),
            Section::make('Checks and mail errors')
                ->description('Every connection test and test email run here, and the errors the application\'s own email ran into (an error that repeats is counted on one line). Kept for '.MailCheckService::KEEP_DAYS.' days. Click a line for the whole answer of the mail server.')
                ->schema([EmbeddedTable::make()]),
        ]);
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('testConnection')
                ->label('Test connection')
                ->icon(Heroicon::OutlinedSignal)
                ->requiresConfirmation()
                ->modalHeading('Test the connection to the mail server')
                ->modalDescription('Connects to the mail server with the settings in use and signs in, then hangs up. No email is sent.')
                ->modalSubmitActionLabel('Test now')
                ->action(function (): void {
                    $check = app(MailCheckService::class)->testConnection($this->checker());
                    $this->announce($check);
                }),
            Action::make('sendTestEmail')
                ->label('Send test email')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->modalHeading('Send a test email')
                ->modalDescription('Sends one short email now (not through the queue) with the settings in use, and shows what the mail server answered.')
                ->fillForm(fn (): array => ['recipient' => Filament::auth()->user()?->email])
                ->schema([
                    TextInput::make('recipient')->label('Send to')->email()->required()->maxLength(255),
                ])
                ->modalSubmitActionLabel('Send')
                ->action(function (array $data): void {
                    $check = app(MailCheckService::class)->sendTestEmail($this->checker(), (string) $data['recipient']);
                    $this->announce($check);
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => MailCheck::query()->with('checkedBy:id,name'))
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime()
                    ->description(fn (MailCheck $record): ?string => $record->occurrences > 1 ? $record->occurrences.' times, last '.$record->last_seen_at?->diffForHumans() : null),
                TextColumn::make('kind')->label('What')
                    ->formatStateUsing(fn (MailCheckKind $state): string => $state->label())
                    ->description(fn (MailCheck $record): ?string => $record->checkedBy?->name),
                TextColumn::make('outcome')->label('Result')->badge()
                    ->formatStateUsing(fn (MailCheckOutcome $state): string => $state->label())
                    ->color(fn (MailCheckOutcome $state): string => $state->color()),
                TextColumn::make('message')->label('Answer')->wrap()->limit(160)
                    ->description(fn (MailCheck $record): ?string => $record->hint),
                TextColumn::make('host')->label('Server')
                    ->formatStateUsing(fn (MailCheck $record): string => $record->host.($record->port !== null ? ':'.$record->port : ''))
                    ->description(fn (MailCheck $record): ?string => $record->recipient !== null ? 'To '.$record->recipient : null)
                    ->placeholder(fn (MailCheck $record): string => $record->mailer),
                TextColumn::make('duration_ms')->label('Took')->formatStateUsing(fn (int $state): string => number_format($state / 1000, 1).' s')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('kind')->label('What')->options(collect(MailCheckKind::cases())->mapWithKeys(fn (MailCheckKind $kind): array => [$kind->value => $kind->label()])->all()),
                SelectFilter::make('outcome')->label('Result')->options(collect(MailCheckOutcome::cases())->mapWithKeys(fn (MailCheckOutcome $outcome): array => [$outcome->value => $outcome->label()])->all()),
            ])
            ->recordActions([
                Action::make('details')
                    ->label('Details')
                    ->icon(Heroicon::OutlinedDocumentMagnifyingGlass)
                    ->modalHeading(fn (MailCheck $record): string => $record->kind->label().' · '.$record->outcome->label())
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->schema([
                        TextEntry::make('message')->label('Answer'),
                        TextEntry::make('hint')->label('What to check')->placeholder('—'),
                        TextEntry::make('settings')->label('Settings it ran with')
                            ->state(fn (MailCheck $record): string => collect([
                                'mailer '.$record->mailer,
                                $record->host !== null ? 'server '.$record->host.':'.$record->port : null,
                                $record->encryption,
                                $record->username !== null ? 'username '.$record->username : null,
                                $record->from_address !== null ? 'from '.$record->from_address : null,
                            ])->filter()->implode(' · ')),
                        TextEntry::make('smtp_log')->label('Conversation with the mail server (sign-in hidden)')
                            ->fontFamily(FontFamily::Mono)->size(TextSize::ExtraSmall)->listWithLineBreaks()
                            ->state(fn (MailCheck $record): array => $record->smtp_log === null ? [] : (preg_split('/\R/', trim($record->smtp_log)) ?: []))
                            ->placeholder('None: the server was not reached, or the mailer does not speak SMTP.'),
                    ]),
            ])
            ->recordAction('details')
            ->emptyStateHeading('No checks yet')
            ->emptyStateDescription('Use "Test connection" or "Send test email" above. Mail errors of the application are listed here too.');
    }

    private function checker(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User && static::canAccess(), 403);

        $key = 'mail-check:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, self::CHECKS_PER_WINDOW)) {
            Notification::make()->title('Too many checks')
                ->body('Try again in '.max(1, (int) ceil(RateLimiter::availableIn($key) / 60)).' minutes.')
                ->warning()->send();

            throw new Halt;
        }

        RateLimiter::hit($key, self::WINDOW_SECONDS);

        return $user;
    }

    private function announce(MailCheck $check): void
    {
        $title = match ($check->outcome) {
            MailCheckOutcome::Passed => $check->kind === MailCheckKind::TestEmail ? 'Test email sent' : 'Connection works',
            MailCheckOutcome::Redirected => 'Test email sent to the test inbox',
            MailCheckOutcome::NotSent => 'Test email not sent',
            MailCheckOutcome::Failed => $check->kind === MailCheckKind::TestEmail ? 'Test email failed' : 'Connection failed',
        };

        Notification::make()->title($title)
            ->body(collect([$check->message, $check->hint])->filter()->implode(' '))
            ->color($check->outcome->color())
            ->icon($check->outcome === MailCheckOutcome::Passed ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedExclamationTriangle)
            ->persistent($check->outcome !== MailCheckOutcome::Passed)
            ->send();

        unset($this->mailSettings);
        $this->flushCachedTableRecords();
    }
}
