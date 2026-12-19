<?php

namespace App\Models;

use App\Enums\ShiftType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\GovernedMasterData;
use Database\Factories\ShiftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A shift a position works in. Name, code, type and timings are kept as HumIQ's shift master keeps them; how attendance
 * is judged on it (grace, absence, overtime) is set in HumIQ only.
 */
#[Fillable(['name', 'code', 'type', 'start_time', 'end_time', 'full_day_minutes', 'break_minutes', 'is_active'])]
class Shift extends Model
{
    /** @use HasFactory<ShiftFactory> */
    use Auditable, BelongsToTenant, GovernedMasterData, HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::saving(function (self $shift): void {
            if ($shift->type === ShiftType::Flexible) {
                $shift->start_time = null;
                $shift->end_time = null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'type' => ShiftType::class,
            'full_day_minutes' => 'integer',
            'break_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * "09:00 AM – 06:00 PM", "10:00 PM – 07:00 AM (next day)" or "Flexible · 8 h"; null while a fixed shift has no
     * timings yet (one carried over from the text field).
     */
    public function timingLabel(): ?string
    {
        if ($this->type === ShiftType::Flexible) {
            return 'Flexible · '.round($this->full_day_minutes / 60, 1).' h';
        }

        if ($this->start_time === null || $this->end_time === null) {
            return null;
        }

        $start = Carbon::parse($this->start_time);
        $end = Carbon::parse($this->end_time);

        return $start->format('h:i A').' – '.$end->format('h:i A').($end->lte($start) ? ' (next day)' : '');
    }

    /**
     * The shift as a choice in a list: "General · 09:00 AM – 06:00 PM", "Flexible · 8 h a day".
     */
    public function optionLabel(): string
    {
        $hours = $this->type === ShiftType::Flexible ? round($this->full_day_minutes / 60, 1).' h a day' : $this->timingLabel();

        return $this->displayName().($hours !== null ? " · {$hours}" : '');
    }
}
