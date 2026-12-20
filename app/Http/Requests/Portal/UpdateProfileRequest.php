<?php

namespace App\Http\Requests\Portal;

use App\Rules\MobileNumber;
use App\Services\NameCase;
use App\Services\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Only the whitelisted profile fields validate here, and CandidatePortalService re-applies the
 * same whitelist — any other key in the payload is ignored.
 */
class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('candidate') !== null;
    }

    /**
     * Names and the number as they are kept, however they were typed (NameCase, PhoneNumber).
     */
    protected function prepareForValidation(): void
    {
        $this->merge(collect($this->only(['alternate_mobile', 'current_city', 'location', 'current_company', 'current_designation']))
            ->filter(fn (mixed $value): bool => is_string($value))
            ->map(fn (string $value, string $field): ?string => match ($field) {
                'alternate_mobile' => PhoneNumber::stored($value),
                'current_city', 'location' => NameCase::person($value),
                default => NameCase::words($value),
            })->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'alternate_mobile' => ['nullable', 'string', 'max:20', new MobileNumber],
            'current_city' => ['nullable', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'current_company' => ['nullable', 'string', 'max:255'],
            'current_designation' => ['nullable', 'string', 'max:255'],
            'notice_period_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'communication_preferences' => ['nullable', 'array'],
            'communication_preferences.email' => ['boolean'],
            'communication_preferences.sms' => ['boolean'],
            'communication_preferences.whatsapp' => ['boolean'],
            'communication_preferences.phone' => ['boolean'],
        ];
    }
}
