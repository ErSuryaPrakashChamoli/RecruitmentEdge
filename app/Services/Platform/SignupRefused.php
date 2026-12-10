<?php

namespace App\Services\Platform;

use RuntimeException;

/**
 * A self-service sign-up that did not go ahead, with a message the visitor may see.
 */
class SignupRefused extends RuntimeException
{
    public static function slugTaken(): self
    {
        return new self('That workspace address is already taken. Choose another.');
    }
}
