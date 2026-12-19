<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Database\Factories\HumiqCatalogueFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The lists HumIQ lets the tenant's connection choose from, as last read (`lists`, see HumiqLists), and which HumIQ
 * record each RMS value stands for where the names differ (`links`: list => RMS value => HumIQ code). One per
 * connection. Written only by HumiqCatalogues; a failed read keeps the lists already here and says why in `last_error`.
 */
#[Fillable(['integration_connection_id', 'lists', 'links', 'fetched_at', 'checked_at', 'last_error'])]
class HumiqCatalogue extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<HumiqCatalogueFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'lists' => 'array',
            'links' => 'array',
            'fetched_at' => 'datetime',
            'checked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<IntegrationConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(IntegrationConnection::class, 'integration_connection_id');
    }
}
