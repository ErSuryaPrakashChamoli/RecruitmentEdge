<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Programme Phase 3 (PB-015): a support case — a platform record ABOUT a tenant (tenant_id names
     * it; empty for a platform-wide problem), like compliance_exports: never tenant data, kept when
     * the tenant is purged. What was reported, how bad it is, who owns it, how to reproduce it, what
     * fixed it, in which version, and who verified the fix. Its history is the platform audit
     * (support_case_*). It holds no customer password, OTP or secret, ever: diagnostics are notes.
     *
     * Additive only: one new table.
     */
    public function up(): void
    {
        Schema::create('support_cases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
            $table->string('title', 200);
            $table->string('module', 40);
            $table->string('severity', 20);
            $table->string('status', 30);
            $table->string('reporter', 255)->nullable();
            $table->text('description');
            $table->text('reproduction_steps')->nullable();
            $table->text('diagnostics')->nullable();
            $table->text('resolution')->nullable();
            $table->string('fix_version', 60)->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'severity'], 'support_cases_status_severity_idx');
            $table->index(['tenant_id', 'status'], 'support_cases_tenant_status_idx');
        });
    }

    /**
     * Development only: a production rollback is a backup restore (docs/runbooks/failed-migration.md).
     */
    public function down(): void
    {
        Schema::dropIfExists('support_cases');
    }
};
