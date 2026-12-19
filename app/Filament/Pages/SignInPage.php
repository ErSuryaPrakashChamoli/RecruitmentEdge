<?php

namespace App\Filament\Pages;

use App\Filament\Support\SignInBrandingForm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Identity\SignInBrandingService;
use App\Services\Tenancy\TenantContext;
use App\Services\Website\WebsiteService;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * This organisation's name, logo and banner on the staff sign-in page, with a preview and the address that opens it.
 * Changed through SignInBrandingService (settings.manage, audited); the platform can change it too, from the tenant.
 */
class SignInPage extends Page
{
    protected string $view = 'filament.pages.sign-in-page';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowRightEndOnRectangle;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 55;

    protected static ?string $navigationLabel = 'Sign-in Page';

    protected static ?string $title = 'Sign-in page';

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->can('settings.manage');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'stage' => app(WebsiteService::class)->signInStage(),
            'client' => app(SignInBrandingService::class)->look($this->tenant()),
            'address' => app(SignInBrandingService::class)->address($this->tenant()),
        ];
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('change')
                ->label('Change name, logo and banner')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->modalHeading('Sign-in page')
                ->modalSubmitActionLabel('Save')
                ->modalWidth(Width::TwoExtraLarge)
                ->fillForm(fn (): array => app(SignInBrandingService::class)->stored($this->tenant()))
                ->schema(SignInBrandingForm::schema(fn (): Tenant => $this->tenant()))
                ->action(fn (array $data) => $this->change($data)),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function change(array $data): void
    {
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof User, 403);

        try {
            app(SignInBrandingService::class)->changeOwn($data, $actor);
        } catch (DomainException $e) {
            Notification::make()->title('Not saved')->body($e->getMessage())->danger()->persistent()->send();

            throw new Halt;
        }

        Notification::make()->title('Sign-in page updated')->success()->send();
    }

    private function tenant(): Tenant
    {
        return TenantContext::current()->requireTenant();
    }
}
