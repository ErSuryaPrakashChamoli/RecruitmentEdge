<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the HR system needs to onboard a selected candidate (expand only):
     *
     * - candidate_onboarding_details (tenant-owned): one row per candidate. Personal, address, family, education,
     *   experience and statutory details live encrypted in one column; the times say when the candidate was sent the
     *   preboarding link and when they submitted it;
     * - candidate_joinings: the employment details of this hire that the offer and the requisition do not say — the shift
     *   and reporting manager where they differ from the requisition's, and what was chosen from HumIQ's own lists
     *   (employee category, team, cost centre …: list => HumIQ code).
     */
    public function up(): void
    {
        Schema::create('candidate_onboarding_details', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'cand_onboarding_tenant_fk')->restrictOnDelete();
            $table->unsignedBigInteger('candidate_id');
            $table->longText('details_encrypted')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'candidate_id'], 'cand_onboarding_candidate_unique');
            $table->foreign(['tenant_id', 'candidate_id'], 'cand_onboarding_candidate_tfk')->references(['tenant_id', 'id'])->on('candidates')->cascadeOnDelete();
            $table->foreign('requested_by', 'cand_onboarding_requested_by_fk')->references('id')->on('employees')->nullOnDelete();
        });

        Schema::table('candidate_joinings', function (Blueprint $table): void {
            $table->foreignId('shift_id')->nullable()->after('remarks')->constrained('shifts')->nullOnDelete();
            $table->foreignId('reporting_manager_id')->nullable()->after('shift_id')->constrained('employees')->nullOnDelete();
            $table->json('humiq_position')->nullable()->after('reporting_manager_id');
        });
    }

    public function down(): void
    {
        Schema::table('candidate_joinings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('shift_id');
            $table->dropConstrainedForeignId('reporting_manager_id');
            $table->dropColumn('humiq_position');
        });

        Schema::dropIfExists('candidate_onboarding_details');
    }
};
