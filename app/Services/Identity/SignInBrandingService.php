<?php

namespace App\Services\Identity;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Branding;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantStorage;
use App\Services\Website\PictureFile;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * An organisation's own name, logo and banner picture on the staff sign-in page (tenants.branding → sign_in). Only the
 * sign-in page reads them: the careers site, candidate messages and letters keep the organisation's own name.
 *
 * Changed by the organisation's administrators (changeOwn: settings.manage) or, for any organisation, by the platform,
 * which checks its own authority and then calls change(). Every change is audited in the organisation's stream. The
 * pictures are public by nature (nobody is signed in on that page): they sit on the public disk inside the
 * organisation's own folder, under a random name.
 *
 * @phpstan-type Look array{name?: ?string, logo?: UploadedFile|string|null, banner?: UploadedFile|string|null}
 */
class SignInBrandingService
{
    public const string DISK = 'public';

    public const string AREA = 'sign-in';

    public const int NAME_LENGTH = 80;

    /**
     * What the page shows: the name (the organisation's own when none is set), the two pictures' addresses, and the
     * initials that stand in for a missing logo.
     *
     * @return array{name: string, logo: ?string, banner: ?string, initials: string}
     */
    public function look(Tenant $tenant): array
    {
        $stored = $this->stored($tenant);
        $name = $stored['name'] ?? Branding::tenantName($tenant);

        return [
            'name' => $name,
            'logo' => $this->url($stored['logo']),
            'banner' => $this->url($stored['banner']),
            'initials' => self::initials($name),
        ];
    }

    /**
     * What is stored: the name, and the pictures' paths on the public disk.
     *
     * @return array{name: ?string, logo: ?string, banner: ?string}
     */
    public function stored(Tenant $tenant): array
    {
        $stored = (array) ($tenant->branding['sign_in'] ?? []);

        return [
            'name' => filled($stored['name'] ?? null) ? (string) $stored['name'] : null,
            'logo' => filled($stored['logo'] ?? null) ? (string) $stored['logo'] : null,
            'banner' => filled($stored['banner'] ?? null) ? (string) $stored['banner'] : null,
        ];
    }

    /**
     * The address that always opens the sign-in page with this organisation's look.
     */
    public function address(Tenant $tenant): string
    {
        return url('/admin/'.$tenant->slug);
    }

    /**
     * The current organisation's administrators change its look.
     *
     * @param  Look  $look
     */
    public function changeOwn(array $look, User $actor): Tenant
    {
        if (! $actor->can('settings.manage')) {
            throw new DomainException('Changing the sign-in page needs the settings.manage permission.');
        }

        $tenant = $this->change(TenantContext::current()->requireTenant(), $look);

        // The context's tenant is re-read, so this request already shows the new look.
        TenantContext::current()->setTenant($tenant);

        return $tenant;
    }

    /**
     * Writes the look; the caller has decided who may. A picture is a new upload, the stored path to keep it, or null to
     * remove it. Any other path is refused, so a form can never point the page at someone else's file.
     *
     * @param  Look  $look
     *
     * @throws DomainException with a message for the person changing it
     */
    public function change(Tenant $tenant, array $look): Tenant
    {
        $name = trim((string) ($look['name'] ?? ''));

        if (mb_strlen($name) > self::NAME_LENGTH) {
            throw new DomainException('Keep the name to '.self::NAME_LENGTH.' characters.');
        }

        // Both pictures are checked before anything is written.
        $uploads = [];

        foreach (['logo', 'banner'] as $picture) {
            if (($look[$picture] ?? null) instanceof UploadedFile) {
                $uploads[$picture] = PictureFile::check((string) $look[$picture]->getRealPath());
            }
        }

        $disk = Storage::disk(self::DISK);
        $written = [];

        try {
            [$changed, $replaced] = TenantContext::current()->run($tenant, fn (): array => DB::transaction(function () use ($tenant, $look, $name, $uploads, $disk, &$written): array {
                /** @var Tenant $locked */
                $locked = Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
                $before = $this->stored($locked);
                $after = ['name' => $name === '' ? null : $name];

                foreach (['logo', 'banner'] as $picture) {
                    $value = $look[$picture] ?? null;

                    if (isset($uploads[$picture])) {
                        $after[$picture] = TenantStorage::path(self::AREA).'/'.Str::lower(Str::random(32)).'.'.$uploads[$picture]->extension();
                        $written[] = $after[$picture];
                        $disk->put($after[$picture], $uploads[$picture]->contents(), ['visibility' => 'public']);
                    } elseif (blank($value) || $value === $before[$picture]) {
                        $after[$picture] = blank($value) ? null : $before[$picture];
                    } else {
                        throw new DomainException('The sign-in page changed while you were editing it. Open it again and repeat your change.');
                    }
                }

                if ($after === $before) {
                    return [$locked, []];
                }

                $branding = (array) ($locked->branding ?? []);
                $branding['sign_in'] = array_filter($after, filled(...));
                $locked->forceFill(['branding' => $branding])->save();
                AuditLog::record($locked, 'sign_in_branding_changed', $before, $after);

                return [$locked, array_values(array_filter(array_diff([$before['logo'], $before['banner']], [$after['logo'], $after['banner']])))];
            }));
        } catch (\Throwable $e) {
            $disk->delete($written);

            throw $e;
        }

        $disk->delete($replaced);

        return $changed;
    }

    /**
     * "FynnEdge Consulting" → "FC"; one word gives its first two letters.
     */
    public static function initials(string $name): string
    {
        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $name) ?: []));

        return mb_strtoupper(match (count($words)) {
            0 => '•',
            1 => mb_substr($words[0], 0, 2),
            default => mb_substr($words[0], 0, 1).mb_substr($words[1], 0, 1),
        });
    }

    private function url(?string $path): ?string
    {
        return $path !== null && Storage::disk(self::DISK)->exists($path) ? Storage::disk(self::DISK)->url($path) : null;
    }
}
