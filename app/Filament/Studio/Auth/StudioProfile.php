<?php

namespace App\Filament\Studio\Auth;

use Filament\Auth\Pages\EditProfile;
use Filament\Schemas\Schema;

/**
 * Website studio: the member's own account — name, password and the authenticator app (Filament's multi-factor
 * section). The e-mail address is the sign-in and is changed only by a platform operator (remove and invite again).
 */
class StudioProfile extends EditProfile
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getNameFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
            $this->getCurrentPasswordFormComponent(),
        ]);
    }
}
