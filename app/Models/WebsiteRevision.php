<?php

namespace App\Models;

use App\Enums\WebsiteRevisionStatus;
use Database\Factories\WebsiteRevisionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One whole-site copy of the public website (App\Services\Website\WebsiteService): pages, menus, footer, SEO,
 * tracking and settings as one document, so a publish switches everything visitors see at once and a restore brings
 * back a consistent site. Platform-owned (no tenant_id); changed only through WebsiteService.
 */
#[Fillable(['status', 'content', 'note', 'created_by', 'updated_by', 'published_by', 'published_at'])]
class WebsiteRevision extends Model
{
    /** @use HasFactory<WebsiteRevisionFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => WebsiteRevisionStatus::class,
            'content' => 'array',
            'published_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }
}
