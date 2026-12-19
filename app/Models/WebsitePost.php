<?php

namespace App\Models;

use App\Enums\WebsitePostStatus;
use Database\Factories\WebsitePostFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A blog article on the public website (App\Services\Website\WebsitePostService). Visitors see it when it is
 * published and its publish date has come (a later date schedules it) and the blog is switched on. Platform-owned.
 */
#[Fillable(['slug', 'title', 'excerpt', 'body', 'cover', 'category', 'tags', 'author_name', 'author_role', 'status', 'published_at', 'featured', 'seo_title', 'seo_description', 'noindex', 'created_by', 'updated_by'])]
class WebsitePost extends Model
{
    /** @use HasFactory<WebsitePostFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => WebsitePostStatus::class,
            'published_at' => 'datetime',
            'tags' => 'array',
            'featured' => 'boolean',
            'noindex' => 'boolean',
        ];
    }

    /**
     * Posts visitors may see now.
     */
    #[Scope]
    protected function visible(Builder $query): void
    {
        $query->where('status', WebsitePostStatus::Published->value)->whereNotNull('published_at')->where('published_at', '<=', now());
    }

    public function isVisible(): bool
    {
        return $this->status === WebsitePostStatus::Published && $this->published_at !== null && $this->published_at->lte(now());
    }

    public function isScheduled(): bool
    {
        return $this->status === WebsitePostStatus::Published && $this->published_at !== null && $this->published_at->isFuture();
    }

    /**
     * Draft, Scheduled or Published, for the editor.
     */
    public function stateLabel(): string
    {
        return match (true) {
            $this->isScheduled() => 'Scheduled',
            $this->isVisible() => 'Published',
            default => 'Draft',
        };
    }

    public function categorySlug(): ?string
    {
        return filled($this->category) ? Str::slug((string) $this->category) : null;
    }

    /**
     * Minutes to read the body at about 220 words a minute (at least one).
     */
    public function readingMinutes(): int
    {
        return max(1, (int) ceil(str_word_count(strip_tags((string) $this->body)) / 220));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
