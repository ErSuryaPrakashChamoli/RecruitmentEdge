<?php

namespace App\Filament\Pages\Auth\Concerns;

use Filament\Support\Components\Attributes\Unexposed;

/**
 * The pages a signed-out person sees (sign-in, "forgot password", choose a password) share one split layout: HumIQ and
 * the website's hero on the left, the organisation's logo and name over the form on the right
 * (resources/views/filament/layouts/sign-in.blade.php).
 */
trait UsesSignInLayout
{
    protected static string $layout = 'filament.layouts.sign-in';

    /**
     * The layout shows the logo, so the page's own header does not repeat it.
     */
    #[Unexposed]
    public function hasLogo(): bool
    {
        return false;
    }
}
