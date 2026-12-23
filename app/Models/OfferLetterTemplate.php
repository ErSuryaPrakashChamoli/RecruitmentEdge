<?php

namespace App\Models;

use App\Enums\OfferLetterDesign;
use App\Enums\OfferLetterTemplateFormat;
use App\Enums\OfferLetterType;
use App\Models\Casts\StoredJson;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\ForPositions;
use App\Services\OfferLetterDetails;
use App\Services\OfferPosition;
use Database\Factories\OfferLetterTemplateFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Admin-maintained offer letter wording: rich text with merge tags edited in the panel, or a Word
 * (.docx) file with ${merge_tag} placeholders that admins download, edit and upload again (see
 * OfferLetterRenderer). At most one template is the default — saving one as default clears the flag
 * on the others (each change audited). The seeded system template ("Standard Offer Letter") is the
 * fallback for every offer, so it can never be deleted or deactivated; its file can still be
 * replaced or restored.
 *
 * A letter can carry the company's logo (logo_path, a picture on the private disk) and, unless switched off, a watermark of
 * the company's name and "Confidential" across every page (owner, 2026-12-23).
 *
 * A letter that names terms RMS has no field for (probation, notice) keeps their usual values in letter_details, and with
 * them who usually signs it for the company: as many people as company_signatures says. See OfferLetterDetails.
 *
 * Each offer gets the letter chosen for it, else the one made for its position (applies_to, ForPositions), else the
 * default. A letter is of one type (owner, 2026-12-23): an offer of employment, or the engagement of a consultant; an offer
 * only ever gets a letter of its own type, and only an employment letter can be the default. humiq_company_code is the
 * company the letter is usually issued by, as HumIQ knows it.
 *
 * Phase 8.6 (D8.6-011): the wording and Word file are versioned — every change records an immutable
 * OfferLetterTemplateVersion (the content in force before the first recorded change is captured
 * too), and a superseded Word file is kept, never deleted. A template that offers or issued letters
 * refer to, or that has version history, is deactivated rather than deleted.
 */
#[Fillable(['name', 'letter_type', 'humiq_company_code', 'format', 'body', 'file_path', 'applies_to', 'attach_breakup', 'design', 'footer', 'logo_path', 'watermark', 'letter_details', 'company_signatures', 'is_default', 'is_active', 'is_system', 'version', 'created_by'])]
class OfferLetterTemplate extends Model
{
    /** @use HasFactory<OfferLetterTemplateFactory> */
    use Auditable, BelongsToTenant, ForPositions, HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['attach_breakup' => true, 'design' => 'plain', 'watermark' => true, 'letter_type' => 'employment'];

    /**
     * Directory on the local (private) disk where Word template files are stored.
     */
    public const FILE_DIRECTORY = 'offer-letter-templates';

    /**
     * Where the logos of letters are kept, inside the organisation's own folder on the local (private) disk.
     */
    public const LOGO_AREA = 'offer-letter-logos';

    /**
     * The attributes whose change is a new version of the letter's content.
     *
     * @var array<int, string>
     */
    public const array CONTENT_ATTRIBUTES = ['format', 'body', 'file_path'];

    protected static function booted(): void
    {
        static::saving(function (OfferLetterTemplate $template): void {
            if ($template->is_system && ! $template->is_active) {
                throw new DomainException('The standard offer letter is the fallback for every offer and cannot be deactivated.');
            }

            if ($template->letter_type === OfferLetterType::Consultant) {
                if ($template->is_system) {
                    throw new DomainException('The standard offer letter is the fallback for employment offers and stays an employment letter.');
                }

                // The default is what an employment offer gets when no letter fits it.
                $template->is_default = false;
                $template->attach_breakup = false;
            }

            if ($template->isDirty(['letter_details', 'company_signatures'])) {
                $noLongerAsked = array_slice(OfferLetterDetails::signatures(), max(1, (int) $template->company_signatures));
                $template->letter_details = OfferLetterDetails::clean(Arr::except($template->letter_details ?? [], $noLongerAsked));
            }
        });

        // The content in force before the first recorded change is kept as version 1.
        static::updating(function (OfferLetterTemplate $template): void {
            if ($template->isDirty(self::CONTENT_ATTRIBUTES) && ! $template->versions()->exists()) {
                $original = (new static)->forceFill(collect(self::CONTENT_ATTRIBUTES)->mapWithKeys(fn (string $key) => [$key => $template->getRawOriginal($key)])->all());
                $template->recordVersion($original, 1);
                $template->version = 1;
            }
        });

        static::saved(function (OfferLetterTemplate $template): void {
            if ($template->is_default) {
                // One at a time (not a mass update) so each cleared default is audited.
                static::query()
                    ->whereKeyNot($template->getKey())
                    ->where('is_default', true)
                    ->get()
                    ->each(fn (OfferLetterTemplate $other) => $other->update(['is_default' => false]));
            }
        });

        static::updated(function (OfferLetterTemplate $template): void {
            // Letters already issued carry the picture in their PDF. Before the version is saved, which forgets the old path.
            if ($template->wasChanged('logo_path') && filled($old = $template->getOriginal('logo_path'))) {
                Storage::disk('local')->delete($old);
            }

            if ($template->wasChanged(self::CONTENT_ATTRIBUTES)) {
                $template->ensureCurrentVersion();
            }
        });

        static::deleting(function (OfferLetterTemplate $template): void {
            if ($template->is_system) {
                throw new DomainException('The standard offer letter cannot be deleted.');
            }

            if ($template->isReferenced()) {
                throw new DomainException('This template is used by offers or issued letters, or has version history — deactivate it instead.');
            }
        });

        static::deleted(function (OfferLetterTemplate $template): void {
            Storage::disk('local')->delete(array_values(array_filter([$template->file_path, $template->logo_path])));
        });
    }

    /**
     * The version matching the template's current content, recording a new one when the content
     * has changed since the last version (or no version exists yet).
     */
    public function ensureCurrentVersion(?int $createdBy = null): OfferLetterTemplateVersion
    {
        $hash = OfferLetterTemplateVersion::hashOf($this);
        $latest = $this->versions()->orderByDesc('version')->first();

        if ($latest !== null && $latest->content_hash === $hash) {
            return $latest;
        }

        $version = $this->recordVersion($this, ($latest?->version ?? 0) + 1, $createdBy);
        $this->forceFill(['version' => $version->version])->saveQuietly();

        return $version;
    }

    public function isReferenced(): bool
    {
        return $this->offers()->exists()
            || OfferLetter::query()->where('offer_letter_template_id', $this->getKey())->exists()
            || $this->versions()->exists();
    }

    /**
     * @return HasMany<OfferLetterTemplateVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(OfferLetterTemplateVersion::class);
    }

    private function recordVersion(OfferLetterTemplate $content, int $number, ?int $createdBy = null): OfferLetterTemplateVersion
    {
        return $this->versions()->create([
            'version' => $number,
            'format' => $content->format,
            'body' => $content->body,
            'file_path' => $content->file_path,
            'content_hash' => OfferLetterTemplateVersion::hashOf($content),
            'created_by' => $createdBy ?? auth()->user()?->employee_id,
        ]);
    }

    protected function casts(): array
    {
        return [
            'format' => OfferLetterTemplateFormat::class,
            'letter_type' => OfferLetterType::class,
            'attach_breakup' => 'boolean',
            'design' => OfferLetterDesign::class,
            'letter_details' => StoredJson::class,
            'company_signatures' => 'integer',
            'watermark' => 'boolean',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'is_system' => 'boolean',
            'version' => 'integer',
        ];
    }

    /**
     * @return array<int, int> the ids of the SigningAuthority records that usually sign this letter
     */
    public function usualSigners(): array
    {
        return array_values(Arr::only($this->letter_details ?? [], OfferLetterDetails::signatures()));
    }

    /**
     * The template an offer of this type gets when none is chosen for it. A consultant gets the consultant letter made for
     * the position, else the first one there is, else none: the standard letter offers employment.
     */
    public static function for(OfferPosition $position, OfferLetterType $type = OfferLetterType::Employment): ?self
    {
        $ofType = static::query()->where('is_active', true)->where('letter_type', $type->value)->orderBy('id')->get();
        $best = $ofType->filter(fn (self $candidate): bool => $candidate->fits($position))->sortByDesc(fn (self $candidate): int => count($candidate->applies_to ?? []))->first();

        return $best ?? match ($type) {
            OfferLetterType::Employment => static::defaultTemplate(),
            OfferLetterType::Consultant => $ofType->first(fn (self $candidate): bool => blank($candidate->applies_to)) ?? $ofType->first(),
        };
    }

    /**
     * The active letters a recruiter can choose for an offer of this type, and the one it already has.
     *
     * @return array<int, string> id => name
     */
    public static function options(OfferLetterType $type, ?int $current = null): array
    {
        return static::query()
            ->where(fn ($query) => $query->where(fn ($query) => $query->where('is_active', true)->where('letter_type', $type->value))->when($current, fn ($query, int $chosen) => $query->orWhereKey($chosen)))
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (self $template): array => [$template->id => $template->name.($template->is_active ? '' : ' (not in use any more)')])
            ->all();
    }

    /**
     * The template offers use when none is made for their position: the active default, falling back to
     * the protected system template.
     */
    public static function defaultTemplate(): ?self
    {
        return static::query()->where('is_default', true)->where('is_active', true)->where('letter_type', OfferLetterType::Employment->value)->first()
            ?? static::systemTemplate();
    }

    public static function systemTemplate(): ?self
    {
        return static::query()->where('is_system', true)->first();
    }

    public function isWord(): bool
    {
        return $this->format === OfferLetterTemplateFormat::Word;
    }

    public function hasFile(): bool
    {
        return filled($this->file_path) && Storage::disk('local')->exists($this->file_path);
    }

    /**
     * The file of the letter's logo, or null when it has none.
     */
    public function logoFile(): ?string
    {
        return filled($this->logo_path) && Storage::disk('local')->exists($this->logo_path) ? Storage::disk('local')->path($this->logo_path) : null;
    }

    public function absoluteFilePath(): string
    {
        return Storage::disk('local')->path((string) $this->file_path);
    }

    public function downloadFileName(): string
    {
        return Str::slug($this->name).'.docx';
    }

    /**
     * @return HasMany<Offer, $this>
     */
    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }
}
