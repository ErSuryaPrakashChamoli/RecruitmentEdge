<?php

namespace App\Services\Platform\Commercial;

use App\Models\User;
use App\Services\ClientRegion;
use DateTimeZone;
use DomainException;

/**
 * SaaS-3: what a new tenant is provisioned with. The slug identifies the request: provisioning
 * the same slug again returns the same tenant (or finishes it), never a second one.
 *
 * The country decides what the tenant's amounts, days, phone numbers and forms look like (ClientRegion). Currency and time
 * zone are the country's own unless they are given.
 */
final readonly class ProvisioningRequest
{
    public string $country;

    public string $currency;

    public string $timezone;

    public function __construct(
        public string $slug,
        public string $name,
        public string $ownerEmail,
        public string $planCode,
        public ?int $trialDays = null,
        public ?string $ownerName = null,
        public ?string $legalName = null,
        ?string $timezone = null,
        public string $locale = 'en',
        ?string $currency = null,
        ?string $country = null,
    ) {
        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])$/', $slug) !== 1) {
            throw new DomainException('A tenant slug is 3–63 lower-case letters, digits and hyphens.');
        }

        if (in_array($slug, ['admin', 'portal', 'careers', 'invitations', 'organisations', 'api', 'platform', 'webhooks', 'files', 'health', 'livewire'], true)) {
            throw new DomainException("\"{$slug}\" is reserved.");
        }

        if (trim($name) === '') {
            throw new DomainException('A tenant needs a name.');
        }

        if (filter_var(User::normaliseEmail($ownerEmail), FILTER_VALIDATE_EMAIL) === false) {
            throw new DomainException('The owner needs a valid email address.');
        }

        if ($trialDays !== null && ($trialDays < 1 || $trialDays > 90)) {
            throw new DomainException('A trial lasts 1 to 90 days.');
        }

        $this->country = strtoupper(trim($country ?: ClientRegion::INDIA));
        $ownCurrency = isset(ClientRegion::countries()[$this->country]) ? ClientRegion::currencyOf($this->country)
            : throw new DomainException("\"{$this->country}\" is not a country code. Use the two letters, like IN, AE or US.");

        $this->currency = strtoupper(trim($currency ?: $ownCurrency ?? throw new DomainException('Say which currency the tenant pays in: its country has none of its own.')));
        $this->timezone = trim($timezone ?: ClientRegion::timezoneOf($this->country) ?? throw new DomainException('Say which time zone the tenant works in: its country has several.'));

        if (preg_match('/^[A-Z]{3}$/', $this->currency) !== 1) {
            throw new DomainException("\"{$this->currency}\" is not a currency code. Use the three letters, like INR, AED or USD.");
        }

        if (! in_array($this->timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new DomainException("\"{$this->timezone}\" is not a time zone. Use a name like Asia/Dubai.");
        }
    }

    /**
     * What makes a repeated request "the same" request.
     *
     * @return array{name: string, owner: string, plan: string}
     */
    public function fingerprint(): array
    {
        return ['name' => trim($this->name), 'owner' => User::normaliseEmail($this->ownerEmail), 'plan' => $this->planCode];
    }
}
