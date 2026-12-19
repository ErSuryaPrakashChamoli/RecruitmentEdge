<?php

namespace App\Filament\Pages\Auth;

use App\Filament\Pages\Auth\Concerns\UsesSignInLayout;
use Filament\Auth\Pages\PasswordReset\ResetPassword;

/**
 * Filament's "choose a new password" page (opened from the mailed link), in the sign-in page's layout.
 */
class StaffResetPassword extends ResetPassword
{
    use UsesSignInLayout;
}
