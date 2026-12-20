<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The salary breakup of an offer (expand only):
     *
     * - salary_structures (tenant-owned): how a CTC is split, made by the client's administrator: its components, which
     *   statutory items it gives, and the positions it is for;
     * - statutory_rule_changes (tenant-owned): a law that changed, recorded by the administrator from a date, on top of
     *   what config statutory_rules ships;
     * - offers and offer_revisions: the structure chosen (none: the one for the position), what was typed or left out for
     *   this person, and the breakup as it was worked out. They are terms of the offer, so a revision carries them too.
     */
    public function up(): void
    {
        Schema::create('salary_structures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('name');
            $table->json('components');
            $table->json('statutory');
            $table->json('applies_to')->nullable();
            $table->string('humiq_structure_code', 64)->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'name'], 'salary_structures_tenant_name_unique');
            $table->foreign('created_by', 'salary_structures_created_by_fk')->references('id')->on('employees')->nullOnDelete();
        });

        Schema::create('statutory_rule_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('code', 16);
            $table->string('state', 2)->nullable();
            $table->date('effective_from');
            $table->json('parameters');
            $table->string('source', 500);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'code', 'state', 'effective_from'], 'statutory_rule_changes_lookup');
            $table->foreign('created_by', 'statutory_rule_changes_created_by_fk')->references('id')->on('employees')->nullOnDelete();
        });

        foreach (['offers', 'offer_revisions'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->unsignedBigInteger('salary_structure_id')->nullable()->after('joining_bonus');
                $table->json('salary_options')->nullable()->after('salary_structure_id');
                $table->json('salary_breakup')->nullable()->after('salary_options');
                $table->foreign('salary_structure_id', "{$name}_salary_structure_fk")->references('id')->on('salary_structures')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['offers', 'offer_revisions'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->dropForeign("{$name}_salary_structure_fk");
                $table->dropColumn(['salary_structure_id', 'salary_options', 'salary_breakup']);
            });
        }

        Schema::dropIfExists('statutory_rule_changes');
        Schema::dropIfExists('salary_structures');
    }
};
