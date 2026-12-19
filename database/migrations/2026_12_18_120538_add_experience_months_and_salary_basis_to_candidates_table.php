<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Experience is now entered in years and months: two decimal places keep every month exact
 * (one place turned 3 months into 0.3 years = 3.6 months). Salaries are entered per month, and
 * each says whether it is CTC or net pay. Existing figures keep a null basis (stated as before).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidates', function (Blueprint $table): void {
            $table->decimal('total_experience', 5, 2)->nullable()->change();
            $table->decimal('relevant_experience', 5, 2)->nullable()->change();
            $table->string('current_salary_basis', 20)->nullable()->after('current_salary');
            $table->string('expected_salary_basis', 20)->nullable()->after('expected_salary');
        });
    }

    public function down(): void
    {
        Schema::table('candidates', function (Blueprint $table): void {
            $table->dropColumn(['current_salary_basis', 'expected_salary_basis']);
            $table->decimal('total_experience', 4, 1)->nullable()->change();
            $table->decimal('relevant_experience', 4, 1)->nullable()->change();
        });
    }
};
