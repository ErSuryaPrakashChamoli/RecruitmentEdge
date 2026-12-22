<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\SigningAuthorityFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * A person who signs offer letters for the company: name, designation and the picture of their signature. A letter says
 * how many of them sign and who they usually are (OfferLetterTemplate); for one offer somebody else can be chosen
 * (OfferLetterDetails). Kept by whoever manages the letters, and deactivated rather than deleted.
 */
#[Fillable(['name', 'designation', 'signature_path', 'is_active'])]
class SigningAuthority extends Model
{
    /** @use HasFactory<SigningAuthorityFactory> */
    use Auditable, BelongsToTenant, HasFactory;

    /** Directory on the private disk where the signatures are stored. */
    public const string FILE_DIRECTORY = 'signing-authorities';

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new DomainException('Signing authorities are deactivated, never deleted.');
        });

        // A letter that went out holds the signature itself, so nothing needs the replaced picture any more.
        static::updated(function (SigningAuthority $authority): void {
            $replaced = $authority->getRawOriginal('signature_path');

            if ($authority->wasChanged('signature_path') && filled($replaced)) {
                DB::afterCommit(fn () => Storage::disk('local')->delete($replaced));
            }
        });
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * Whether a letter can carry their signature: only then can they be chosen, and only then does a letter go out with it.
     */
    public function canSign(): bool
    {
        return $this->is_active && $this->hasSignature();
    }

    public function hasSignature(): bool
    {
        return filled($this->signature_path) && Storage::disk('local')->exists($this->signature_path);
    }

    public function absoluteSignaturePath(): ?string
    {
        return $this->hasSignature() ? Storage::disk('local')->path((string) $this->signature_path) : null;
    }

    /**
     * "Anita Rao, Head of HR", as it is said in lists and in the audit log.
     */
    public function label(): string
    {
        return "{$this->name}, {$this->designation}";
    }

    /**
     * The people who can be chosen to sign a letter.
     *
     * @return array<int, string> id => label
     */
    public static function options(): array
    {
        return static::query()->where('is_active', true)->orderBy('name')->get()
            ->filter(fn (SigningAuthority $authority): bool => $authority->canSign())
            ->mapWithKeys(fn (SigningAuthority $authority): array => [$authority->id => $authority->label()])
            ->all();
    }

    /**
     * The letters they usually sign.
     *
     * @return Collection<int, OfferLetterTemplate>
     */
    public function letters(): Collection
    {
        return OfferLetterTemplate::query()->where('company_signatures', '>', 0)->orderBy('name')->get()
            ->filter(fn (OfferLetterTemplate $letter): bool => in_array($this->id, $letter->usualSigners(), true))
            ->values();
    }
}
