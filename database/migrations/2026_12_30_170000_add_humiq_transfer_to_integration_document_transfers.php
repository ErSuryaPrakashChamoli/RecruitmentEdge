<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether a handed-over file arrived, as HumIQ's status endpoint says (expand only):
     *
     * - humiq_transfer: queued, stored, failed or refused; null until it was read;
     * - humiq_problem: why HumIQ did not take it.
     */
    public function up(): void
    {
        Schema::table('integration_document_transfers', function (Blueprint $table): void {
            $table->string('humiq_transfer', 16)->nullable()->after('humiq_status');
            $table->string('humiq_problem', 300)->nullable()->after('humiq_transfer');
        });
    }

    public function down(): void
    {
        Schema::table('integration_document_transfers', function (Blueprint $table): void {
            $table->dropColumn(['humiq_transfer', 'humiq_problem']);
        });
    }
};
