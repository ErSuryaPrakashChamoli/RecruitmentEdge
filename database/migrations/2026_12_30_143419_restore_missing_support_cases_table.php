<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A database was found (2026-12-18) without support_cases although its migration is recorded as
     * run, so running the migrations did not bring it back and the platform overview failed. Where the
     * table is missing, its own migration creates it again, empty; everywhere else nothing happens.
     */
    public function up(): void
    {
        if (Schema::hasTable('support_cases')) {
            return;
        }

        (require database_path('migrations/2026_10_10_115437_create_support_cases_table.php'))->up();
    }

    /**
     * The table belongs to the migration that first created it.
     */
    public function down(): void {}
};
