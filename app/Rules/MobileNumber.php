<?php

namespace App\Rules;

use App\Services\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A mobile number of the client's own country (ten digits in India), or one from abroad with its country code.
 * A contact's number may also be a landline: it only has to be complete.
 */
class MobileNumber implements ValidationRule
{
    public function __construct(private readonly bool $orLandline = false) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $number = is_string($value) ? $value : null;

        if (! ($this->orLandline ? PhoneNumber::isContact($number) : PhoneNumber::isMobile($number))) {
            $fail($this->orLandline ? PhoneNumber::contactMessage() : PhoneNumber::message());
        }
    }
}
