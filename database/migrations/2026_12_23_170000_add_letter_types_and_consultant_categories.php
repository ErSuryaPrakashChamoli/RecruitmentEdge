<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner's request (2026-12-23): two kinds of letter, and what the recruiter fills in before an offer is raised.
 *
 * - consultant_categories (tenant-owned): the categories an independent consultant is engaged in, each with its target,
 *   qualifying basis and referral fee, kept by whoever manages the letters. Deactivated, never deleted.
 * - offer_letter_templates.letter_type: employment (every letter there is) or consultant; humiq_company_code: the company
 *   the letter is usually issued by, as HumIQ knows it.
 * - offers.letter_type (employment for every offer made before) and consultant_category_id, also on revisions; and what
 *   HumIQ is told at the hand-over, chosen on the offer and carried to the joining: reporting manager, shift and HumIQ's
 *   own lists (humiq_position, as on candidate_joinings).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consultant_categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('name', 100);
            $table->string('description')->nullable();
            $table->string('target', 60);
            $table->string('target_unit', 100);
            $table->string('target_period', 20);
            $table->string('qualifying_basis');
            $table->string('referral_fee', 100);
            $table->string('referral_fee_basis', 150);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'name'], 'consultant_categories_name_unique');
        });

        Schema::table('offer_letter_templates', function (Blueprint $table): void {
            $table->string('letter_type', 20)->default('employment')->after('name');
            $table->string('humiq_company_code', 64)->nullable()->after('letter_type');
        });

        Schema::table('offers', function (Blueprint $table): void {
            $table->string('letter_type', 20)->default('employment');
            $table->unsignedBigInteger('consultant_category_id')->nullable();
            $table->unsignedBigInteger('reporting_manager_id')->nullable();
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->json('humiq_position')->nullable();

            $table->foreign('consultant_category_id', 'offers_consultant_category_fk')->references('id')->on('consultant_categories')->nullOnDelete();
            $table->foreign('reporting_manager_id', 'offers_reporting_manager_fk')->references('id')->on('employees')->nullOnDelete();
            $table->foreign('shift_id', 'offers_shift_fk')->references('id')->on('shifts')->nullOnDelete();
        });

        Schema::table('offer_revisions', function (Blueprint $table): void {
            $table->unsignedBigInteger('consultant_category_id')->nullable();
            $table->foreign('consultant_category_id', 'offer_revisions_consultant_category_fk')->references('id')->on('consultant_categories')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('offer_revisions', function (Blueprint $table): void {
            $table->dropForeign('offer_revisions_consultant_category_fk');
            $table->dropColumn('consultant_category_id');
        });

        Schema::table('offers', function (Blueprint $table): void {
            $table->dropForeign('offers_consultant_category_fk');
            $table->dropForeign('offers_reporting_manager_fk');
            $table->dropForeign('offers_shift_fk');
            $table->dropColumn(['letter_type', 'consultant_category_id', 'reporting_manager_id', 'shift_id', 'humiq_position']);
        });

        Schema::table('offer_letter_templates', fn (Blueprint $table) => $table->dropColumn(['letter_type', 'humiq_company_code']));
        Schema::dropIfExists('consultant_categories');
    }
};
