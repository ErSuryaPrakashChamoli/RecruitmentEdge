<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\CalendarConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An employee's connected Google/Microsoft calendar. Tokens are encrypted at rest, hidden from
 * serialisation and excluded from audit diffs (Auditable skips hidden attributes). Written only
 * by CalendarConnectionService (OAuth callback, token refresh, disconnect).
 */
#[Fillable(['employee_id', 'provider', 'account_email', 'access_token', 'refresh_token', 'token_expires_at', 'calendar_id', 'calendar_name', 'granted_scopes', 'status', 'last_error', 'connected_at', 'last_synced_at'])]
#[Hidden(['access_token', 'refresh_token'])]
class CalendarConnection extends Model
{
    /** @use HasFactory<CalendarConnectionFactory> */
    use Auditable, BelongsToTenant, HasFactory;

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'granted_scopes' => 'array',
            'connected_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function tokenExpired(): bool
    {
        return $this->token_expires_at === null || $this->token_expires_at->subMinute()->isPast();
    }

    /**
     * Whether the account owner granted this scope. Connections made before scopes were recorded
     * (granted_scopes null) were granted everything the app asked for then.
     */
    public function grantedScope(string $scope): bool
    {
        return $this->granted_scopes === null || in_array($scope, $this->granted_scopes, true);
    }

    public function calendarLabel(): string
    {
        return $this->calendar_name ?? ($this->calendar_id === 'primary' ? 'Primary calendar' : $this->calendar_id);
    }
}
