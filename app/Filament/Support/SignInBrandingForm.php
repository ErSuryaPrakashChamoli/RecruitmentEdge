<?php

namespace App\Filament\Support;

use App\Models\Tenant;
use App\Services\Branding;
use App\Services\Identity\SignInBrandingService;
use App\Services\Website\PictureFile;
use Closure;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Str;

/**
 * An organisation's name, logo and banner on the sign-in page: one form for its own administrators (Sign-in page) and
 * for the platform (a tenant's page). SignInBrandingService checks and stores the pictures, so the fields hand over the
 * upload itself.
 */
final class SignInBrandingForm
{
    /**
     * A picture chosen or dropped over the current one is refused with a message: the current one is removed first.
     * Filament's own replacement deletes the saved file and then clears the field before the new upload has started, so
     * saving would leave the page with no picture at all.
     */
    private const string REMOVE_BEFORE_REPLACING = <<<'JS'
        if (pond) {
            pond.setOptions({ allowReplace: false })
            pond.on('warning', () => (error = 'Remove the current picture first, then choose the new one.'))
        }
        JS;

    /**
     * @param  Closure(): Tenant  $tenant
     * @return list<TextInput|FileUpload>
     */
    public static function schema(Closure $tenant): array
    {
        return [
            TextInput::make('name')->label('Name')->maxLength(SignInBrandingService::NAME_LENGTH)
                ->placeholder(fn (): string => Branding::tenantName($tenant()))
                ->helperText('Shown on the sign-in page only. Blank: the organisation\'s own name.'),
            self::picture('logo', 'Logo', 'PNG or WebP with a transparent background, about 200 pixels tall. Without one, the initials are shown.', $tenant),
            self::picture('banner', 'Banner picture', 'Fills the left side of the page behind the words, about 1400 × 1600 pixels. Without one, the standard picture is shown.', $tenant),
        ];
    }

    /**
     * @param  Closure(): Tenant  $tenant
     */
    private static function picture(string $name, string $label, string $help, Closure $tenant): FileUpload
    {
        return FileUpload::make($name)->label($label)->helperText($help.' Up to '.(PictureFile::MAX_KB / 1024).' MB.')
            ->disk(SignInBrandingService::DISK)->visibility('public')->storeFiles(false)
            ->image()->acceptedFileTypes(array_keys(PictureFile::MIMES))->maxSize(PictureFile::MAX_KB)
            ->extraAlpineAttributes(['x-effect' => self::REMOVE_BEFORE_REPLACING], merge: true)
            // The stored file has a random name; the person sees which picture it is.
            ->getUploadedFileUsing(fn (FileUpload $component, string $file): ?array => $component->getUploadedFile($file, 'Current '.Str::lower($label).'.'.pathinfo($file, PATHINFO_EXTENSION)))
            // The only saved file this field may name is the one stored now.
            ->preventFilePathTampering(allowFilePathUsing: fn (string $file): bool => app(SignInBrandingService::class)->stored($tenant())[$name] === $file);
    }
}
