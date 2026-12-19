<?php

namespace App\Models;

use App\Services\Website\WebsiteMediaLibrary;
use Database\Factories\WebsiteMediaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * An image in the public website's media library (App\Services\Website\WebsiteMediaLibrary): the logo, favicon, share
 * images and pictures on pages and posts. The file sits on the public disk under website/ with a random, never-reused
 * name. Platform-owned marketing material, never a tenant's data.
 */
#[Fillable(['key', 'title', 'alt', 'original_name', 'mime', 'bytes', 'width', 'height', 'path', 'uploaded_by'])]
class WebsiteMedia extends Model
{
    /** @use HasFactory<WebsiteMediaFactory> */
    use HasFactory;

    protected $table = 'website_media';

    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    public function url(): string
    {
        return Storage::disk(WebsiteMediaLibrary::DISK)->url($this->path);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
