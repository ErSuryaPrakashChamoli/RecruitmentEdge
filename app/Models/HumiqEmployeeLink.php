<?php

namespace App\Models;

use App\Enums\HumiqJoiningStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The HumIQ employee a candidate became: HumIQ's employee id and the employee code HumIQ generated
 * (RMS never generates one), with the joining status HumIQ last reported. Written only by
 * HumiqLifecycleHandler from signed HumIQ webhooks; a code HumIQ's HR changed later is followed by
 * HumiqReconciliation. Unique per connection on the candidate, the
 * employee id and the employee code, so a code is never associated twice.
 */
#[Fillable([
    'integration_connection_id', 'candidate_id', 'candidate_application_id', 'offer_id', 'humiq_employee_id', 'humiq_employee_code',
    'joining_status', 'joined_on', 'expected_joining_date', 'last_event_type', 'last_event_at',
])]
class HumiqEmployeeLink extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'joining_status' => HumiqJoiningStatus::class,
            'joined_on' => 'date',
            'expected_joining_date' => 'date',
            'last_event_at' => 'datetime',
        ];
    }

    /**
     * The employee code to show in RMS: HumIQ gives it when its HR marks the person as joined (owner, 2026-12-28), and
     * what it sends before that only stands in for one.
     */
    public function givenCode(): ?string
    {
        return $this->joining_status === HumiqJoiningStatus::Joined ? $this->humiq_employee_code : null;
    }

    /**
     * @return BelongsTo<Candidate, $this>
     */
    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    /**
     * @return BelongsTo<IntegrationConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(IntegrationConnection::class, 'integration_connection_id');
    }
}
