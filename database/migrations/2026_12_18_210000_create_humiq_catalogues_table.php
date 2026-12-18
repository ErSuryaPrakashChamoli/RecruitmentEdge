<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * HumIQ hand-over contract 1.2 (expand only):
     *
     * - humiq_catalogues (tenant-owned): the lists HumIQ lets this connection choose from (company,
     *   location, department, designation, grade, level, employment type, salary structure), as last
     *   read from HumIQ, and which HumIQ record each RMS value stands for. One per connection;
     * - offers: what HumIQ needs for this person's salary and RMS has no field for — HumIQ's codes of
     *   the company, grade, level and salary structure chosen from those lists.
     */
    public function up(): void
    {
        Schema::create('humiq_catalogues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('integration_connection_id');
            $table->json('lists')->nullable();
            $table->json('links')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamps();

            $table->unique('integration_connection_id', 'humiq_catalogues_connection_unique');
            $table->foreign(['tenant_id', 'integration_connection_id'], 'humiq_catalogues_conn_tfk')->references(['tenant_id', 'id'])->on('integration_connections')->cascadeOnDelete();
        });

        Schema::table('offers', function (Blueprint $table): void {
            $table->string('humiq_company_code', 64)->nullable()->after('expected_joining_date');
            $table->string('humiq_grade_code', 64)->nullable()->after('humiq_company_code');
            $table->string('humiq_level_code', 64)->nullable()->after('humiq_grade_code');
            $table->string('humiq_structure_code', 64)->nullable()->after('humiq_level_code');
        });
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $table): void {
            $table->dropColumn(['humiq_company_code', 'humiq_grade_code', 'humiq_level_code', 'humiq_structure_code']);
        });

        Schema::dropIfExists('humiq_catalogues');
    }
};
