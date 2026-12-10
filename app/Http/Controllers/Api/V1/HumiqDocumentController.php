<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ConnectionStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\IntegrationConnection;
use App\Models\IntegrationDocumentTransfer;
use App\Models\IntegrationOutboxEvent;
use App\Models\Tenant;
use App\Services\Api\ApiException;
use App\Services\Integrations\Humiq\HumiqDocuments;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The read-only document link HumIQ pulls a handed-over file from: a signed URL that expires within
 * 24 hours, naming only an opaque transfer reference. The tenant is the transfer's. Served only while
 * the link is valid, the tenant usable, the HumIQ connection switched on and the file unchanged since
 * its SHA-256 was announced; every fetch is counted and audited. Never cached.
 */
class HumiqDocumentController extends Controller
{
    public function __invoke(Request $request, string $reference, HumiqDocuments $documents): StreamedResponse
    {
        if (! $request->hasValidSignature()) {
            throw new ApiException('invalid_signature', 'This document link is invalid or has expired.', 403);
        }

        // An opaque reference behind a valid signature; the tenant is not known yet (reviewed crossing).
        /** @var IntegrationDocumentTransfer|null $transfer */
        $transfer = preg_match('/^doc_[a-z0-9]{40}$/', $reference) === 1
            ? IntegrationDocumentTransfer::query()->withoutTenancy()->where('reference', $reference)->first()
            : null;

        if ($transfer === null) {
            throw new ApiException('not_found', 'No such document.', 404);
        }

        $tenant = Tenant::query()->find($transfer->tenant_id);

        if ($tenant === null || ! $tenant->isUsable()) {
            throw ApiException::forbidden('unavailable', 'This document is not available.');
        }

        TenantContext::current()->setTenant($tenant);

        $event = IntegrationOutboxEvent::query()->find($transfer->integration_outbox_id);
        $connection = $event !== null ? IntegrationConnection::query()->find($event->integration_connection_id) : null;

        if ($connection?->status !== ConnectionStatus::Active || $transfer->expires_at->isPast()) {
            throw ApiException::forbidden('unavailable', 'This document is not available.');
        }

        $file = $documents->file($transfer) ?? throw new ApiException('gone', 'The document was changed or removed after it was handed over.', 410);

        DB::transaction(function () use ($transfer, $connection): void {
            IntegrationDocumentTransfer::query()->whereKey($transfer->getKey())->update([
                'fetch_count' => DB::raw('fetch_count + 1'),
                'first_fetched_at' => $transfer->first_fetched_at ?? now(),
                'last_fetched_at' => now(),
                'updated_at' => now(),
            ]);

            AuditLog::asActor('integration', null, fn () => AuditLog::record($transfer, 'humiq_document_fetched', null, ['reference' => $transfer->reference, 'document_type' => $transfer->document_type]), $connection);
        });

        return Storage::disk('local')->download($file['path'], $file['name'], [
            'Content-Type' => $file['mime'],
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
