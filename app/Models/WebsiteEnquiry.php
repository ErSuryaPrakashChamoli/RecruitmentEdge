<?php

namespace App\Models;

use App\Enums\WebsiteEnquiryStatus;
use Database\Factories\WebsiteEnquiryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A "talk to sales" submission from the public website — the platform operator's own prospect record, never a
 * tenant's data. The visitor's address is kept only as a keyed hash, for spotting repeated abuse.
 */
#[Fillable(['name', 'email', 'company', 'job_title', 'phone', 'team_size', 'interest', 'message', 'source_path', 'attribution', 'status', 'ip_hash', 'handled_by', 'handled_at'])]
class WebsiteEnquiry extends Model
{
    /** @use HasFactory<WebsiteEnquiryFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => WebsiteEnquiryStatus::class,
            'attribution' => 'array',
            'handled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }
}
