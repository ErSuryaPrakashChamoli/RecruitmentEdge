<?php

namespace App\Models;

use App\Enums\MailCheckKind;
use App\Enums\MailCheckOutcome;
use App\Models\Concerns\BelongsToTenant;
use App\Services\Communication\MailCheckService;
use Database\Factories\MailCheckFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of the email (SMTP) check: a connection test or test email an administrator ran, or a mail error the
 * application ran into. Written only by MailCheckService; the password is never stored, sign-in lines of the SMTP
 * conversation are masked.
 *
 * @see MailCheckService
 */
#[Fillable([
    'kind', 'outcome', 'mailer', 'host', 'port', 'encryption', 'username', 'from_address', 'recipient', 'message', 'hint',
    'smtp_log', 'duration_ms', 'fingerprint', 'occurrences', 'last_seen_at', 'checked_by',
])]
class MailCheck extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<MailCheckFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'kind' => MailCheckKind::class,
            'outcome' => MailCheckOutcome::class,
            'port' => 'integer',
            'duration_ms' => 'integer',
            'occurrences' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function checkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }
}
