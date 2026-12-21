<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The monthly net pay the interviewer of the final round proposes, beside their feedback (owner, 2026-12-21).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interview_feedback', function (Blueprint $table): void {
            $table->decimal('proposed_net_salary', 12, 2)->nullable()->after('feedback');
        });
    }

    public function down(): void
    {
        Schema::table('interview_feedback', function (Blueprint $table): void {
            $table->dropColumn('proposed_net_salary');
        });
    }
};
