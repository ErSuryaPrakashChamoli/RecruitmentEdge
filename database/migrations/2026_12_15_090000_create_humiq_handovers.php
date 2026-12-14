<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * HumIQ hand-over contract 1.1 (expand only):
     *
     * - humiq_handovers (tenant-owned): RMS's formal hand-over of an accepted offer to HumIQ — its
     *   reference (HO-…), who approved it and when, RMS's preboarding completion, the latest
     *   candidate.handed_over event, HumIQ's acknowledgements (on hold / rejected, with who must act)
     *   and what the daily reconciliation read from HumIQ's status endpoint. One per application per
     *   connection; composite tenant keys to the connection and the candidate;
     * - integration_document_transfers: the document id RMS sends (returned by HumIQ in
     *   document.correction_requested and the status endpoint), whether RMS verified the file, and
     *   HumIQ's verdict on it (status, HR's correction note);
     * - integration_outbox: HumIQ's acknowledgement of each event (on_hold / rejected / given_up and
     *   its reasons), shown with the event.
     */
    public function up(): void
    {
        Schema::create('humiq_handovers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('integration_connection_id');
            $table->string('reference', 40);
            $table->unsignedBigInteger('candidate_id');
            $table->unsignedBigInteger('candidate_application_id');
            $table->unsignedBigInteger('offer_id')->nullable();
            $table->unsignedBigInteger('candidate_joining_id')->nullable();
            $table->unsignedBigInteger('outbox_event_id')->nullable();
            $table->string('status', 20);
            $table->string('action_by', 10)->nullable();
            $table->json('reasons')->nullable();
            $table->timestamp('handed_over_at');
            $table->timestamp('preboarding_completed_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('times_sent')->default(1);
            $table->string('last_acknowledgement', 60)->nullable();
            $table->timestamp('last_acknowledged_at')->nullable();
            $table->string('humiq_status', 20)->nullable();
            $table->string('humiq_employee_code', 64)->nullable();
            $table->json('humiq_readiness')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamp('next_reconcile_at')->nullable();
            $table->string('reconcile_error', 255)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'reference'], 'humiq_handovers_reference_unique');
            $table->unique(['integration_connection_id', 'candidate_application_id'], 'humiq_handovers_application_unique');
            $table->index(['tenant_id', 'candidate_id'], 'humiq_handovers_candidate_idx');
            $table->index(['tenant_id', 'status', 'next_reconcile_at'], 'humiq_handovers_reconcile_idx');
            $table->foreign(['tenant_id', 'integration_connection_id'], 'humiq_handovers_conn_tfk')->references(['tenant_id', 'id'])->on('integration_connections')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'candidate_id'], 'humiq_handovers_candidate_tfk')->references(['tenant_id', 'id'])->on('candidates')->cascadeOnDelete();
        });

        Schema::table('integration_document_transfers', function (Blueprint $table): void {
            $table->string('document_id', 64)->nullable()->after('reference');
            $table->boolean('verified')->nullable()->after('sha256');
            $table->string('humiq_status', 20)->nullable()->after('last_fetched_at');
            $table->string('correction', 500)->nullable()->after('humiq_status');
            $table->timestamp('correction_requested_at')->nullable()->after('correction');

            $table->index(['tenant_id', 'document_id'], 'int_doc_transfers_document_idx');
        });

        Schema::table('integration_outbox', function (Blueprint $table): void {
            $table->string('humiq_outcome', 20)->nullable()->after('humiq_status');
            $table->json('humiq_reasons')->nullable()->after('humiq_outcome');
            $table->timestamp('humiq_outcome_at')->nullable()->after('humiq_reasons');
        });
    }

    public function down(): void
    {
        Schema::table('integration_outbox', function (Blueprint $table): void {
            $table->dropColumn(['humiq_outcome', 'humiq_reasons', 'humiq_outcome_at']);
        });

        Schema::table('integration_document_transfers', function (Blueprint $table): void {
            $table->dropIndex('int_doc_transfers_document_idx');
            $table->dropColumn(['document_id', 'verified', 'humiq_status', 'correction', 'correction_requested_at']);
        });

        Schema::dropIfExists('humiq_handovers');
    }
};
