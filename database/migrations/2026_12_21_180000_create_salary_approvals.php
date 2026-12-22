<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The salary of an offer is approved before the candidate gets it (expand only; owner's request, 2026-12-21):
     *
     * - salary_approval_levels (tenant-owned): who approves and in which order, set by the client's administrator. A client
     *   without a level works as before, so nothing changes until the first one is saved. A level taken away is only soft
     *   deleted, because requests on their way still go through it;
     * - salary_approvals (tenant-owned): one request for the salary of an offer, or of a revision of it: the salary as it
     *   was sent, and as it stands after the levels so far;
     * - salary_approval_steps (tenant-owned): each level of a request, with who decided, when, what was said and, where the
     *   level changed it, the salary from then on.
     */
    public function up(): void
    {
        Schema::create('salary_approval_levels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'salary_approval_levels_tenant_fk')->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('name', 80);
            $table->string('approver', 24);
            $table->json('user_ids')->nullable();
            $table->string('role_key', 64)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'id'], 'salary_approval_levels_tenant_id_key');
        });

        Schema::create('salary_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'salary_approvals_tenant_fk')->restrictOnDelete();
            $table->unsignedBigInteger('offer_id');
            $table->unsignedBigInteger('offer_revision_id')->nullable();
            $table->string('status', 20);
            $table->string('note', 1000)->nullable();
            $table->json('sent_salary');
            $table->json('salary');
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('close_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'salary_approvals_tenant_id_key');
            $table->index(['tenant_id', 'status'], 'salary_approvals_status_idx');
            $table->foreign(['tenant_id', 'offer_id'], 'salary_approvals_offer_tfk')->references(['tenant_id', 'id'])->on('offers')->restrictOnDelete();
            $table->foreign(['tenant_id', 'offer_revision_id'], 'salary_approvals_revision_tfk')->references(['tenant_id', 'id'])->on('offer_revisions')->restrictOnDelete();
            $table->foreign('requested_by', 'salary_approvals_requested_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('closed_by', 'salary_approvals_closed_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('salary_approval_steps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'salary_approval_steps_tenant_fk')->restrictOnDelete();
            $table->unsignedBigInteger('salary_approval_id');
            $table->unsignedBigInteger('level_id');
            $table->unsignedSmallInteger('position');
            $table->string('name', 80);
            $table->string('status', 20);
            $table->json('changed_salary')->nullable();
            $table->string('remarks', 500)->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['salary_approval_id', 'position'], 'salary_approval_steps_position_unique');
            $table->foreign(['tenant_id', 'salary_approval_id'], 'salary_approval_steps_approval_tfk')->references(['tenant_id', 'id'])->on('salary_approvals')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'level_id'], 'salary_approval_steps_level_tfk')->references(['tenant_id', 'id'])->on('salary_approval_levels')->restrictOnDelete();
            $table->foreign('decided_by', 'salary_approval_steps_decided_by_fk')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_approval_steps');
        Schema::dropIfExists('salary_approvals');
        Schema::dropIfExists('salary_approval_levels');
    }
};
