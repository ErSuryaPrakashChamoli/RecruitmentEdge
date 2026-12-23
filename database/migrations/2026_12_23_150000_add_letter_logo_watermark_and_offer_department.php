<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner's request (2026-12-23):
 *
 * - offer_letter_templates: the company's logo on the letter (a picture on the private disk), and a watermark of the
 *   company's name and "Confidential" across every page, on unless switched off.
 * - offers and offer_revisions: the department and employment type of this offer, like its designation and location.
 *   Empty means the requisition's, so every offer made before keeps what it had.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offer_letter_templates', function (Blueprint $table): void {
            $table->string('logo_path')->nullable()->after('footer');
            $table->boolean('watermark')->default(true)->after('logo_path');
        });

        foreach (['offers', 'offer_revisions'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->unsignedBigInteger('department_id')->nullable()->after('designation_id');
                $table->string('employment_type')->nullable()->after('department_id');
                $table->foreign('department_id', "{$name}_department_fk")->references('id')->on('departments')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['offers', 'offer_revisions'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->dropForeign("{$name}_department_fk");
                $table->dropColumn(['department_id', 'employment_type']);
            });
        }

        Schema::table('offer_letter_templates', fn (Blueprint $table) => $table->dropColumn(['logo_path', 'watermark']));
    }
};
