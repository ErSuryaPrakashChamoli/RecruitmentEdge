<?php

namespace App\Filament\Resources\Users\Actions;

use App\Enums\Entitlement;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Support\NameInput;
use App\Models\Role;
use App\Models\User;
use App\Services\Entitlements\EntitlementService;
use App\Services\Identity\TenantInvitationService;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Exceptions\Halt;

/**
 * SaaS-2: adding someone to the organisation. The administrator chooses the roles (only ones they
 * may grant) and, optionally, the employee record, and how the person gets in: an emailed
 * invitation, or a first password the administrator sets and hands over. TenantInvitationService
 * enforces every rule. The confirmation of an emailed invitation is the same whether or not the
 * address already has an identity on the platform (S1-01).
 */
class InviteMemberAction
{
    private const string BY_EMAIL = 'email';

    private const string BY_PASSWORD = 'password';

    public static function make(): Action
    {
        return Action::make('inviteMember')
            ->label('Invite member')
            ->icon('heroicon-o-envelope')
            ->visible(fn (): bool => auth()->user()?->can('create', User::class) ?? false)
            // SaaS-3: no free staff seat, no invitation (acceptance takes the seat; both refuse anyway).
            ->disabled(fn (): bool => ! app(EntitlementService::class)->canAdd(Entitlement::MembersActiveMax))
            ->tooltip(fn (): ?string => app(EntitlementService::class)->canAdd(Entitlement::MembersActiveMax) ? null : Entitlement::MembersActiveMax->unavailableMessage())
            ->schema([
                Radio::make('method')
                    ->label('How should they get access?')
                    ->options([
                        self::BY_EMAIL => 'Email an invitation',
                        self::BY_PASSWORD => 'Set a password myself',
                    ])
                    ->descriptions([
                        self::BY_EMAIL => 'They get a link to join this organisation and choose their own password.',
                        self::BY_PASSWORD => 'They can sign in straight away. No email is sent: you give them the password.',
                    ])
                    ->default(self::BY_EMAIL)
                    ->required()
                    ->live(),
                TextInput::make('email')
                    ->label('Email address')
                    ->email()
                    ->required()
                    ->maxLength(255),
                NameInput::make('name')
                    ->label(fn (Get $get): string => $get('method') === self::BY_PASSWORD ? 'Name' : 'Name (optional)')
                    ->required(fn (Get $get): bool => $get('method') === self::BY_PASSWORD),
                UserForm::firstPasswordInput()
                    ->visible(fn (Get $get): bool => $get('method') === self::BY_PASSWORD),
                Select::make('employee_id')
                    ->label('Link to employee record')
                    ->options(fn (): array => UserForm::employeeOptions(null))
                    ->searchable()
                    ->helperText('Only current employees in your hierarchy without a login are listed.'),
                CheckboxList::make('roles')
                    ->options(fn (): array => Role::query()->forCurrentTenant()->orderBy('name')->pluck('name', 'id')->all())
                    ->disableOptionWhen(fn (string $value): bool => ! UserForm::canGrant((int) $value))
                    ->helperText('You can only grant roles whose permissions you hold; protected roles only by their holders.')
                    ->columns(2)
                    ->required(),
            ])
            ->action(function (array $data): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);

                $setsPassword = $data['method'] === self::BY_PASSWORD;

                try {
                    if ($setsPassword) {
                        self::notifyPasswordOutcome(app(TenantInvitationService::class)->inviteWithPassword($data, $data['password'], $actor), (string) $data['email']);

                        return;
                    }

                    app(TenantInvitationService::class)->invite($data, $actor);
                } catch (DomainException $e) {
                    Notification::make()->title($setsPassword ? 'Member not added' : 'Invitation not sent')->body($e->getMessage())->danger()->persistent()->send();

                    throw new Halt;
                }

                Notification::make()->title('Invitation sent')->body('An invitation to join was sent to '.User::normaliseEmail((string) $data['email']).'.')->success()->send();
            });
    }

    /**
     * Tells the administrator whether the password they set is in use. It is not when the address
     * belongs to someone who must confirm it themselves ($user null): handing it over would be
     * pointless, so they are told — without saying what is known about the address (S1-01).
     */
    public static function notifyPasswordOutcome(?User $user, string $email): void
    {
        $email = User::normaliseEmail($email);

        if ($user === null) {
            Notification::make()
                ->title('Password not used — invitation emailed')
                ->body("{$email} has to be confirmed by its owner, so an invitation link was sent there instead. Do not hand over the password.")
                ->warning()->persistent()->send();

            return;
        }

        Notification::make()
            ->title('Member added')
            ->body("{$user->name} can sign in now with {$email} and the password you set, at ".Filament::getPanel('admin')->getLoginUrl())
            ->success()->persistent()->send();
    }
}
