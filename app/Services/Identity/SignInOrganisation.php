<?php

namespace App\Services\Identity;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Services\Platform\SelfServiceSignupService;
use Illuminate\Support\Facades\Cookie;

/**
 * Whose name, logo and banner the staff sign-in page shows. Nobody is signed in there and its address names no
 * organisation, so it is, in this order:
 *
 * 1. the organisation of the page the person was opening (/admin/{organisation}/…), so that address works as an
 *    organisation's own sign-in link;
 * 2. the organisation this browser last worked in (a cookie, set when a member enters an organisation);
 * 3. the only organisation on the server, unless visitors can sign up for their own.
 *
 * It decides the look of the page and nothing else: anyone may sign in from any organisation's page, and what they may
 * open is decided by their memberships. Only a usable organisation is ever shown. The cookie holds the public id,
 * encrypted and authenticated by EncryptCookies, so it cannot be edited to name another organisation.
 */
class SignInOrganisation
{
    public const string COOKIE = 're_organisation';

    /**
     * A year after the person last entered the organisation.
     */
    public const int MINUTES = 60 * 24 * 365;

    public function remember(Tenant $tenant): void
    {
        Cookie::queue(self::COOKIE, (string) $tenant->public_id, self::MINUTES);
    }

    public function current(): ?Tenant
    {
        return $this->opening() ?? $this->remembered() ?? $this->only();
    }

    private function opening(): ?Tenant
    {
        $intended = request()->hasSession() ? request()->session()->get('url.intended') : null;
        $path = is_string($intended) ? (string) parse_url($intended, PHP_URL_PATH) : '';

        return preg_match('#/admin/([a-z0-9-]+)(?:/|$)#', $path, $match) === 1 ? $this->usable('slug', $match[1]) : null;
    }

    private function remembered(): ?Tenant
    {
        $publicId = request()->cookie(self::COOKIE);

        return is_string($publicId) && $publicId !== '' ? $this->usable('public_id', $publicId) : null;
    }

    private function only(): ?Tenant
    {
        if (SelfServiceSignupService::isEnabled()) {
            return null;
        }

        $tenants = Tenant::query()->whereIn('status', TenantStatus::usableValues())->limit(2)->get();

        return $tenants->count() === 1 && $tenants->first()->isUsable() ? $tenants->first() : null;
    }

    private function usable(string $column, string $value): ?Tenant
    {
        $tenant = Tenant::query()->where($column, $value)->first();

        return $tenant?->isUsable() ? $tenant : null;
    }
}
