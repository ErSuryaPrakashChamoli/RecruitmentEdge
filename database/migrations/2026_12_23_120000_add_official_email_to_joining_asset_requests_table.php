<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The official email address the asset team set up for a new joiner (owner's request, 2026-12-23), shown with the
     * assets they hold. Expand only (a nullable column).
     */
    public function up(): void
    {
        Schema::table('joining_asset_requests', function (Blueprint $table): void {
            $table->string('official_email', 255)->nullable()->after('answer_note');
        });
    }

    public function down(): void
    {
        Schema::table('joining_asset_requests', function (Blueprint $table): void {
            $table->dropColumn('official_email');
        });
    }
};
