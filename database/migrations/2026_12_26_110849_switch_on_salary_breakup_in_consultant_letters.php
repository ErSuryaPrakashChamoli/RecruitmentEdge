<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner's request (2026-12-26): a consultant's letter carries the salary breakup offered, as an employee's does. Until
 * 2026-12-24 a consultant had no salary, so RMS switched "Add the salary breakup" off on every consultant letter saved
 * then, whatever was chosen; it is switched on again. A letter with the Salary breakup or Annexure A tag has the table
 * where the tag stands either way. Employment letters are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('offer_letter_templates')
            ->where('letter_type', 'consultant')
            ->where('attach_breakup', false)
            ->update(['attach_breakup' => true]);
    }

    /**
     * Which letters had it off by RMS's own doing is not kept, so there is nothing to put back.
     */
    public function down(): void {}
};
