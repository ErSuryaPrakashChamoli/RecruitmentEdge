<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who signs offer letters for the company (expand only):
     *
     * - signing_authorities (tenant-owned): the person's name, designation and the picture of their signature;
     * - offer_letter_templates.company_signatures: how many people sign that letter. Empty for the letters there are, which
     *   stay as they are. Who they are is kept with the letter's other details (letter_details).
     */
    public function up(): void
    {
        Schema::create('signing_authorities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('name');
            $table->string('designation');
            $table->string('signature_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('offer_letter_templates', function (Blueprint $table): void {
            $table->unsignedTinyInteger('company_signatures')->nullable()->after('letter_details');
        });
    }

    public function down(): void
    {
        Schema::table('offer_letter_templates', fn (Blueprint $table) => $table->dropColumn('company_signatures'));
        Schema::dropIfExists('signing_authorities');
    }
};
