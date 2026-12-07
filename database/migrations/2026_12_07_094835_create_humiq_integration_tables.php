<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * RMS → HumIQ HRMS integration (expand only). A tenant's HumIQ connection is an
     * integration_connections row of type `humiq`; this adds its health columns and four new
     * tenant-owned tables (tenant_id NOT NULL, restrict on delete, composite tenant keys for every
     * reference between tenant tables):
     *
     * - integration_outbox: one row per committed recruitment change to send, payload encrypted,
     *   ordered per candidate, with its delivery state and HumIQ's receipt;
     * - integration_outbox_attempts: every delivery attempt and HumIQ's answer (code, message);
     * - integration_document_transfers: the documents an event hands over (opaque reference,
     *   SHA-256, link expiry) and whether HumIQ fetched them;
     * - humiq_employee_links: the HumIQ employee (id, code) a candidate became, and their joining
     *   status in HumIQ — at most one per candidate, employee id and employee code per connection.
     */
    public function up(): void
    {
        Schema::table('integration_connections', function (Blueprint $table): void {
            $table->timestamp('last_tested_at')->nullable()->after('consecutive_failures');
            $table->boolean('last_test_ok')->nullable()->after('last_tested_at');
            $table->string('last_test_message', 255)->nullable()->after('last_test_ok');
            $table->timestamp('last_connected_at')->nullable()->after('last_test_message');
            $table->timestamp('last_delivered_at')->nullable()->after('last_connected_at');
            $table->timestamp('last_received_at')->nullable()->after('last_delivered_at');
        });

        Schema::create('integration_outbox', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('integration_connection_id');
            $table->uuid('event_id')->unique();
            $table->string('event_type', 40);
            $table->string('aggregate_type', 20);
            $table->unsignedBigInteger('aggregate_id');
            $table->string('ordering_key', 60);
            $table->unsignedBigInteger('candidate_id')->nullable();
            $table->unsignedBigInteger('candidate_application_id')->nullable();
            $table->unsignedBigInteger('offer_id')->nullable();
            $table->string('candidate_reference', 40)->nullable();
            $table->string('application_reference', 40)->nullable();
            $table->longText('payload')->nullable();
            $table->timestamp('payload_purged_at')->nullable();
            $table->timestamp('documents_expire_at')->nullable();
            $table->timestamp('occurred_at');
            $table->string('status', 20);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_retry_at')->nullable();
            $table->timestamp('claimed_until')->nullable();
            $table->timestamp('last_attempted_at')->nullable();
            $table->unsignedSmallInteger('last_response_status')->nullable();
            $table->string('last_error_code', 60)->nullable();
            $table->string('last_error_message', 255)->nullable();
            $table->string('humiq_event_id', 64)->nullable();
            $table->string('humiq_status', 30)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->unsignedSmallInteger('manual_retries')->default(0);
            $table->timestamp('dismissed_at')->nullable();
            $table->foreignId('dismissed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('dismiss_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'int_outbox_tenant_id_key');
            $table->index(['tenant_id', 'status', 'next_retry_at'], 'int_outbox_due_idx');
            $table->index(['integration_connection_id', 'ordering_key', 'id'], 'int_outbox_order_idx');
            $table->index(['tenant_id', 'candidate_id'], 'int_outbox_candidate_idx');
            $table->index(['tenant_id', 'offer_id'], 'int_outbox_offer_idx');
            $table->foreign(['tenant_id', 'integration_connection_id'], 'int_outbox_conn_tfk')->references(['tenant_id', 'id'])->on('integration_connections')->cascadeOnDelete();
        });

        Schema::create('integration_outbox_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('integration_outbox_id');
            $table->unsignedSmallInteger('attempt');
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->string('error_code', 60)->nullable();
            $table->string('error_message', 255)->nullable();
            $table->boolean('retryable')->default(false);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('attempted_at');
            $table->timestamps();

            $table->index(['tenant_id', 'integration_outbox_id'], 'int_outbox_attempts_event_idx');
            $table->foreign(['tenant_id', 'integration_outbox_id'], 'int_outbox_attempts_event_tfk')->references(['tenant_id', 'id'])->on('integration_outbox')->cascadeOnDelete();
        });

        Schema::create('integration_document_transfers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('integration_outbox_id');
            $table->string('reference', 48)->unique();
            $table->string('document_type', 40);
            $table->string('source_type', 30);
            $table->unsignedBigInteger('source_id');
            $table->string('file_name', 191);
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->char('sha256', 64);
            $table->timestamp('expires_at');
            $table->unsignedInteger('fetch_count')->default(0);
            $table->timestamp('first_fetched_at')->nullable();
            $table->timestamp('last_fetched_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'integration_outbox_id'], 'int_doc_transfers_event_idx');
            $table->foreign(['tenant_id', 'integration_outbox_id'], 'int_doc_transfers_event_tfk')->references(['tenant_id', 'id'])->on('integration_outbox')->cascadeOnDelete();
        });

        Schema::create('humiq_employee_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('integration_connection_id');
            $table->unsignedBigInteger('candidate_id');
            $table->unsignedBigInteger('candidate_application_id')->nullable();
            $table->unsignedBigInteger('offer_id')->nullable();
            $table->string('humiq_employee_id', 64);
            $table->string('humiq_employee_code', 64);
            $table->string('joining_status', 20);
            $table->date('joined_on')->nullable();
            $table->date('expected_joining_date')->nullable();
            $table->string('last_event_type', 60)->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->timestamps();

            $table->unique(['integration_connection_id', 'candidate_id'], 'humiq_links_candidate_unique');
            $table->unique(['integration_connection_id', 'humiq_employee_id'], 'humiq_links_employee_unique');
            $table->unique(['integration_connection_id', 'humiq_employee_code'], 'humiq_links_code_unique');
            $table->index(['tenant_id', 'candidate_id'], 'humiq_links_tenant_candidate_idx');
            $table->foreign(['tenant_id', 'integration_connection_id'], 'humiq_links_conn_tfk')->references(['tenant_id', 'id'])->on('integration_connections')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'candidate_id'], 'humiq_links_candidate_tfk')->references(['tenant_id', 'id'])->on('candidates')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('humiq_employee_links');
        Schema::dropIfExists('integration_document_transfers');
        Schema::dropIfExists('integration_outbox_attempts');
        Schema::dropIfExists('integration_outbox');

        Schema::table('integration_connections', function (Blueprint $table): void {
            $table->dropColumn(['last_tested_at', 'last_test_ok', 'last_test_message', 'last_connected_at', 'last_delivered_at', 'last_received_at']);
        });
    }
};
