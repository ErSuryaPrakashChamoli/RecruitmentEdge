<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Retention and attrition in incentive rules (expand only; owner's request, 2026-12-22). An incentive rule already
     * had a retention period (retention_days, the hold); it now also has attrition clauses
     * (recruitment_incentive_rules.attrition_clauses: "the hire leaves before completing N days: P% is taken back").
     * When a hire's separation is confirmed, the clause that applies takes that share of the incentive back as a
     * recovery adjustment naming the separation (recruiter_incentive_adjustments.hire_separation_id), and the
     * incentive keeps the share and the reason (recovery_percent, recovery_note). Nothing existing is changed: the new
     * columns are empty until a hire leaves.
     */
    public function up(): void
    {
        Schema::table('recruitment_incentive_rules', function (Blueprint $table): void {
            $table->json('attrition_clauses')->nullable()->after('retention_days');
        });

        Schema::table('recruiter_incentive_calculations', function (Blueprint $table): void {
            $table->decimal('recovery_percent', 5, 2)->nullable()->after('retention_due_at');
            $table->string('recovery_note', 255)->nullable()->after('recovery_percent');
        });

        Schema::table('recruiter_incentive_adjustments', function (Blueprint $table): void {
            $table->unsignedBigInteger('hire_separation_id')->nullable()->after('recruiter_incentive_calculation_id');

            $table->index(['tenant_id', 'hire_separation_id'], 'incentive_adjustments_separation_idx');
            $table->foreign(['tenant_id', 'hire_separation_id'], 'incentive_adjustments_separation_tfk')->references(['tenant_id', 'id'])->on('hire_separations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('recruiter_incentive_adjustments', function (Blueprint $table): void {
            $table->dropForeign('incentive_adjustments_separation_tfk');
            $table->dropIndex('incentive_adjustments_separation_idx');
            $table->dropColumn('hire_separation_id');
        });

        Schema::table('recruiter_incentive_calculations', function (Blueprint $table): void {
            $table->dropColumn(['recovery_percent', 'recovery_note']);
        });

        Schema::table('recruitment_incentive_rules', function (Blueprint $table): void {
            $table->dropColumn('attrition_clauses');
        });
    }
};
