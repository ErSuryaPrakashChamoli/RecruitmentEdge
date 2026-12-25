<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner's request (2026-12-24): a consultant is offered a salary structure as an employee is, and every offer names a
 * category with its target.
 *
 * - salary_structures.pay_basis: fixed (every structure there is) or commission, as the administrator marks it.
 * - consultant_categories.referral_fee and referral_fee_basis may be empty: what a person is paid comes from the salary
 *   structure now. Values already saved stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salary_structures', function (Blueprint $table): void {
            $table->string('pay_basis', 20)->default('fixed');
        });

        Schema::table('consultant_categories', function (Blueprint $table): void {
            $table->string('referral_fee', 100)->nullable()->change();
            $table->string('referral_fee_basis', 150)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('salary_structures', fn (Blueprint $table) => $table->dropColumn('pay_basis'));
    }
};
