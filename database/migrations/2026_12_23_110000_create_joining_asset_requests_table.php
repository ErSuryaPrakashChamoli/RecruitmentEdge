<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The assets a recruiter asks the asset team to have ready for a new joiner (owner's request, 2026-12-22): one
     * request per joining, raised once the offer is accepted. The asset team answers ready (with what was allocated),
     * or not ready with why and by when; a joining that will not happen revokes it; a person with the override
     * permission may let someone join before the assets are ready, with a reason. Expand only (a new table).
     */
    public function up(): void
    {
        Schema::create('joining_asset_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'joining_asset_requests_tenant_fk')->restrictOnDelete();
            $table->unsignedBigInteger('candidate_joining_id');
            $table->string('status', 20);
            $table->json('items');
            $table->string('notes', 1000)->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->unsignedBigInteger('answered_by')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->string('answer_note', 1000)->nullable();
            $table->string('not_ready_reason', 500)->nullable();
            $table->date('ready_expected_on')->nullable();
            $table->unsignedBigInteger('go_ahead_by')->nullable();
            $table->timestamp('go_ahead_at')->nullable();
            $table->string('go_ahead_reason', 500)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'joining_asset_requests_tenant_id_key');
            $table->unique(['tenant_id', 'candidate_joining_id'], 'joining_asset_requests_joining_unique');
            $table->index(['tenant_id', 'status'], 'joining_asset_requests_status_idx');
            $table->foreign(['tenant_id', 'candidate_joining_id'], 'joining_asset_requests_joining_tfk')->references(['tenant_id', 'id'])->on('candidate_joinings')->cascadeOnDelete();
            $table->foreign('requested_by', 'joining_asset_requests_requested_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('answered_by', 'joining_asset_requests_answered_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('go_ahead_by', 'joining_asset_requests_go_ahead_by_fk')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('joining_asset_requests');
    }
};
