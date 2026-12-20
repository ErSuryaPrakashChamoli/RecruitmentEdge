<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A filled-in information form can be sent back to the candidate (expand only): the parts that have to change
     * (InformationSheetFields::parts()), the recruiter's note to the candidate, and since when. Empty again once the
     * changed form is in.
     */
    public function up(): void
    {
        Schema::table('candidate_information_sheets', function (Blueprint $table): void {
            $table->json('changes_requested')->nullable()->after('submitted_at');
            $table->string('changes_note', 500)->nullable()->after('changes_requested');
            $table->timestamp('changes_requested_at')->nullable()->after('changes_note');
        });
    }

    public function down(): void
    {
        Schema::table('candidate_information_sheets', function (Blueprint $table): void {
            $table->dropColumn(['changes_requested', 'changes_note', 'changes_requested_at']);
        });
    }
};
